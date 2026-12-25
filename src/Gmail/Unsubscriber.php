<?php declare(strict_types=1);

namespace DG\Google\Gmail;

use Google\Service\Gmail\MessagePartHeader;
use GuzzleHttp\{Client, ClientInterface};
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\FnStream;
use function strlen;
use const FILTER_FLAG_GLOBAL_RANGE, FILTER_FLAG_IPV4;


/**
 * Finds how to unsubscribe from a mailing and performs the one-click way (RFC 8058).
 * The headers it reads are written by the sender of the mail, so they are treated as hostile.
 */
class Unsubscriber
{
	/** Ways to unsubscribe; only the first one can be performed without the user */
	public const
		OneClick = 'oneClick',
		Link = 'link',
		Mailto = 'mailto',
		None = 'none';

	/** Headers the decision is made from */
	public const Headers = ['List-Unsubscribe', 'List-Unsubscribe-Post', 'Authentication-Results'];

	private const ConnectTimeout = 5;
	private const Timeout = 15;

	/** @var \Closure(string): list<string> */
	private readonly \Closure $resolver;


	/**
	 * @param ?\Closure(string): list<string> $resolver  returns IPv4 addresses of a host
	 */
	public function __construct(
		private readonly ClientInterface $httpClient = new Client,
		?\Closure $resolver = null,
	) {
		$this->resolver = $resolver ?? static fn(string $host): array => gethostbynamel($host) ?: [];
	}


	/**
	 * Returns the best way the headers offer and the host it leads to. Never the URL, which identifies the recipient.
	 * @param MessagePartHeader[] $headers
	 * @return array{unsubscribe: self::*, host: ?string}
	 */
	public static function findWay(array $headers): array
	{
		if (($url = self::findOneClickUrl($headers)) !== null) {
			return ['unsubscribe' => self::OneClick, 'host' => self::parseOneClickHost($url)];
		}

		$uris = self::parseUris(self::getHeader($headers, 'List-Unsubscribe'));
		foreach ($uris as $uri) {
			if (preg_match('~^https?://~i', $uri)) {
				$host = preg_match('~^https?://([a-z0-9.-]{1,253})(?:[:/?#]|$)~iD', $uri, $m) ? strtolower($m[1]) : null;
				return ['unsubscribe' => self::Link, 'host' => $host];
			}
		}
		foreach ($uris as $uri) {
			if (preg_match('~^mailto:~i', $uri)) {
				return ['unsubscribe' => self::Mailto, 'host' => null];
			}
		}
		return ['unsubscribe' => self::None, 'host' => null];
	}


	/**
	 * Performs the one-click way.
	 * @param MessagePartHeader[] $headers
	 * @return string  host that accepted the request
	 * @throws Exception  when the headers do not offer it or the request fails
	 */
	public function unsubscribe(array $headers): string
	{
		$url = self::findOneClickUrl($headers);
		if ($url === null) {
			$way = self::findWay($headers);
			throw new Exception(match ($way['unsubscribe']) {
				self::Link => 'The message offers no trustworthy one-click unsubscribing, only a link'
					. ($way['host'] === null ? '' : " to $way[host]")
					. '. The user has to unsubscribe by hand in Gmail.',
				self::Mailto => 'The message offers unsubscribing only by sending an e-mail. The user has to do it by hand in Gmail.',
				default => 'The message offers no way to unsubscribe.',
			});
		}

		$host = (string) self::parseOneClickHost($url);
		$address = $this->resolvePublicAddress($host);
		try {
			$status = $this->httpClient->request('POST', $url, [
				'form_params' => ['List-Unsubscribe' => 'One-Click'],
				'allow_redirects' => false,
				'cookies' => false,
				'http_errors' => false,
				'connect_timeout' => self::ConnectTimeout,
				'timeout' => self::Timeout,
				'proxy' => '', // a proxy would resolve the host again
				'curl' => [CURLOPT_RESOLVE => ["$host:443:$address"]],
				'sink' => self::createDiscardingStream(),
			])->getStatusCode();
		} catch (GuzzleException) {
			// its message holds the URL, so it is not passed on
			throw new Exception("The unsubscribe request to $host got no valid response, so it is not known whether it took effect.");
		}

		if ($status < 200 || $status >= 300) {
			throw new Exception("The unsubscribe request to $host ended with HTTP status $status, so it probably did not take effect. The user has to unsubscribe by hand in Gmail.");
		}
		return $host;
	}


	/**
	 * Returns the URL to post to, or null when the message does not offer the one-click way or it cannot be trusted.
	 * @param MessagePartHeader[] $headers
	 */
	private static function findOneClickUrl(array $headers): ?string
	{
		if (
			strcasecmp(trim(self::getHeader($headers, 'List-Unsubscribe-Post')), 'List-Unsubscribe=One-Click') !== 0
			|| !self::isDkimVerified(self::getHeader($headers, 'Authentication-Results'))
		) {
			return null;
		}
		foreach (self::parseUris(self::getHeader($headers, 'List-Unsubscribe')) as $uri) {
			if (self::parseOneClickHost($uri) !== null) {
				return $uri;
			}
		}
		return null;
	}


	/**
	 * Returns the topmost header of the name, or an empty string. Each server adds its own Authentication-Results
	 * above the received ones, so a lower one may be forged by the sender.
	 * @param MessagePartHeader[] $headers
	 */
	private static function getHeader(array $headers, string $name): string
	{
		foreach ($headers as $header) {
			if (strcasecmp($header->getName(), $name) === 0) {
				return $header->getValue();
			}
		}
		return '';
	}


	/**
	 * Checks whether Google itself verified a DKIM signature of the message.
	 */
	private static function isDkimVerified(string $authenticationResults): bool
	{
		if (str_contains($authenticationResults, '\\')) { // an escaped character can hide where a comment or a string ends
			return false;
		}

		// comments and quoted strings may hold text of the sender; nothing is read past a nested, unclosed or mixed one
		$plain = (string) preg_replace('~"[^"]*"|\([^()"]*\)~', ' ', $authenticationResults);
		$results = explode(';', substr($plain, 0, strcspn($plain, '()"')));
		return strtolower(trim(array_shift($results))) === 'mx.google.com'
			&& preg_grep('~^\s*dkim\s*=\s*pass(?:\s|$)~iD', $results);
	}


	/**
	 * @return list<string>  URIs in angle brackets, as List-Unsubscribe holds them
	 */
	private static function parseUris(string $header): array
	{
		preg_match_all('~<([^<>]+)>~', $header, $m);
		return array_map(fn(string $uri) => (string) preg_replace('~\s+~', '', $uri), $m[1]);
	}


	/**
	 * Returns the host of a URL that may be posted to, or null: only https on the default port and a host name
	 * of public DNS pass. The whole URL is matched, so the HTTP client cannot read a different host from it.
	 */
	private static function parseOneClickHost(string $url): ?string
	{
		return preg_match('~^https://([a-z0-9.-]{1,253})(?::443)?(?:[/?][!-\~]*)?$~iD', $url, $m)
			&& filter_var($m[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
			&& preg_match('~\.[a-z][a-z0-9-]*$~iD', $m[1]) // neither an IP address nor a local name
			? strtolower($m[1])
			: null;
	}


	/**
	 * Returns the address to connect to. One non-public address among them is enough for a refusal.
	 */
	private function resolvePublicAddress(string $host): string
	{
		$addresses = ($this->resolver)($host);
		foreach ($addresses as $address) {
			if (!self::isPublicAddress($address)) {
				throw new Exception("The unsubscribe host $host does not have a public address, the request was not sent.");
			}
		}
		return $addresses[0] ?? throw new Exception("The unsubscribe host $host does not exist, the request was not sent.");
	}


	private static function isPublicAddress(string $address): bool
	{
		return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false
			&& (int) $address < 224; // multicast
	}


	/**
	 * Creates a stream that throws the response body away, since a hostile server may send an endless one.
	 */
	private static function createDiscardingStream(): FnStream
	{
		return new FnStream([
			'isWritable' => fn() => true,
			'isReadable' => fn() => false,
			'isSeekable' => fn() => false,
			'write' => fn(string $data) => strlen($data),
			'getSize' => fn() => null,
			'eof' => fn() => true,
			'close' => fn() => null,
			'__toString' => fn() => '',
		]);
	}
}
