<?php declare(strict_types=1);

use DG\Google\Gmail\{Exception, Unsubscriber};
use Google\Service\Gmail\MessagePartHeader;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\{Request, Response};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';

const Verified = 'mx.google.com;       dkim=pass header.i=@example.com header.s=s1 header.b=abc;       spf=pass (google.com: domain of a@example.com designates 1.2.3.4 as permitted sender) smtp.mailfrom=a@example.com';
const Url = 'https://news.example.com/u/token?x=1';


/** @return list<MessagePartHeader> */
function headers(string $unsubscribe, ?string $post = 'List-Unsubscribe=One-Click', string ...$results): array
{
	$res = [new MessagePartHeader(['name' => 'List-Unsubscribe', 'value' => $unsubscribe])];
	if ($post !== null) {
		$res[] = new MessagePartHeader(['name' => 'List-Unsubscribe-Post', 'value' => $post]);
	}
	foreach ($results ?: [Verified] as $value) {
		$res[] = new MessagePartHeader(['name' => 'Authentication-Results', 'value' => $value]);
	}
	return $res;
}


/** @return array{string, ?string} */
function findWay(array $headers): array
{
	return array_values(Unsubscriber::findWay($headers));
}


/** @param list<string> $addresses */
function createUnsubscriber(MockHandler $handler, array $addresses = ['93.184.215.14']): Unsubscriber
{
	return new Unsubscriber(new Client(['handler' => $handler]), function (string $host) use ($addresses) {
		Assert::same('news.example.com', $host);
		return $addresses;
	});
}


test('ways to unsubscribe', function () {
	Assert::same(['oneClick', 'news.example.com'], findWay(headers('<mailto:u@example.com>, <' . Url . '>')));
	Assert::same(
		['oneClick', 'news.example.com'],
		findWay(headers("<https://News.Example.com:443/u/\r\n token>", ' list-unsubscribe=one-click ')),
	);
	Assert::same(['link', 'news.example.com'], findWay(headers('<mailto:u@example.com>, <' . Url . '>', null)));
	Assert::same(['link', 'news.example.com'], findWay(headers('<http://news.example.com/u>')));
	Assert::same(['mailto', null], findWay(headers('<mailto:u@example.com?subject=unsubscribe>')));
	Assert::same(['none', null], findWay(headers('')));
	Assert::same(['none', null], findWay(headers('<ftp://example.com>, https://example.com/')));
	Assert::same(['none', null], findWay([]));
});


test('the one-click way needs DKIM verified by the topmost header of Google', function () {
	$passes = fn(string ...$results) => findWay(headers('<' . Url . '>', 'List-Unsubscribe=One-Click', ...$results))[0] === 'oneClick';

	Assert::true($passes('mx.google.com; dkim=neutral (body hash did not verify) header.i=@a.com; dkim=pass'));
	Assert::true($passes(Verified, 'mx.google.com; dkim=fail'));

	Assert::false($passes('mx.google.com; dkim=fail', Verified));
	Assert::false($passes('mx.evil.com; dkim=pass', Verified));
	Assert::false($passes('mx.google.com.evil.com; dkim=pass'));
	Assert::false($passes('mx.google.com; dkim=passed'));
	Assert::false($passes('mx.google.com; arc=pass; spf=pass smtp.mailfrom="; dkim=pass "@evil.com'));
	Assert::false($passes('mx.google.com; spf=pass (domain of ; dkim=pass ) smtp.mailfrom=a@evil.com'));
	Assert::false($passes('mx.google.com; spf=pass (domain of (x) ; dkim=pass ) smtp.mailfrom=a@evil.com'));
	Assert::false($passes('mx.google.com; spf=pass smtp.mailfrom="; dkim=pass '));
	Assert::false($passes('dkim=pass'));
	Assert::false($passes('mx.google.com; spf=pass (domain of a\\) ; dkim=pass ; \\(b@evil.com) smtp.mailfrom=x; dkim=fail'));
	Assert::false($passes('mx.google.com; spf=pass smtp.mailfrom="a\\" ; dkim=pass ; \\"b"@evil.com; dkim=fail'));
	Assert::false($passes('mx.google.com; spf=pass (domain of "a) ; dkim=pass ; (b"@evil.com) smtp.mailfrom=x; dkim=fail'));
	Assert::false($passes(''));
	Assert::same('link', findWay(array_slice(headers('<' . Url . '>'), 0, 2))[0]);
});


test('only https to a public host name on the default port may be posted to', function () {
	$refused = [
		'http://news.example.com/u' => 'news.example.com',
		'https://news.example.com:8443/u' => 'news.example.com',
		'https://user@news.example.com/u' => null,
		'https://news.example.com\@evil.com/u' => null,
		'https://news.example.com#@evil.com/u' => 'news.example.com',
		'https://news.example.com./u' => 'news.example.com.',
		'https://localhost/u' => 'localhost',
		'https://127.0.0.1/u' => '127.0.0.1',
		'https://2130706433/u' => '2130706433',
		'https://0x7f.0x0.0x0.0x1/u' => '0x7f.0x0.0x0.0x1',
		'https://[::1]/u' => null,
		'https://-a.example.com/u' => '-a.example.com',
		'https://news.example.com/žluťoučký' => 'news.example.com',
		'https://' => null,
	];
	foreach ($refused as $url => $host) {
		Assert::same(['link', $host], findWay(headers("<$url>")), $url);
	}
	Assert::same(['oneClick', 'xn--luouk-kva2mya.cz'], findWay(headers('<https://xn--luouk-kva2mya.cz?u>')));
	Assert::same(['oneClick', 'news.example.com'], findWay(headers('<https://127.0.0.1/>, <' . Url . '>')));
});


test('the request carries nothing but the one-click form', function () {
	$handler = new MockHandler([new Response(202, [], 'Bye')]);
	Assert::same('news.example.com', createUnsubscriber($handler)->unsubscribe(headers('<' . Url . '>')));

	$request = $handler->getLastRequest();
	Assert::same('POST', $request->getMethod());
	Assert::same(Url, (string) $request->getUri());
	Assert::same('List-Unsubscribe=One-Click', (string) $request->getBody());
	$headers = $request->getHeaders();
	ksort($headers);
	Assert::same(['Content-Type', 'Host', 'User-Agent'], array_values(array_diff(array_keys($headers), ['Content-Length'])));

	$options = $handler->getLastOptions();
	Assert::same([CURLOPT_RESOLVE => ['news.example.com:443:93.184.215.14']], $options['curl']);
	Assert::false($options['allow_redirects']);
	Assert::false($options['cookies']);
	Assert::same('', $options['proxy']);
	Assert::true($options['timeout'] <= 15);
});


test('a host with a non-public address gets no request', function () {
	$addresses = [
		'127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0',
		'224.0.0.1', '240.0.0.1', '255.255.255.255', '::1', '::ffff:127.0.0.1', 'fe80::1', '',
	];
	foreach ($addresses as $address) {
		$handler = new MockHandler([new Response]);
		Assert::exception(
			fn() => createUnsubscriber($handler, ['93.184.215.14', $address])->unsubscribe(headers('<' . Url . '>')),
			Exception::class,
			'The unsubscribe host news.example.com does not have a public address, the request was not sent.',
		);
		Assert::null($handler->getLastRequest());
	}

	$handler = new MockHandler([new Response]);
	Assert::exception(
		fn() => createUnsubscriber($handler, [])->unsubscribe(headers('<' . Url . '>')),
		Exception::class,
		'The unsubscribe host news.example.com does not exist, the request was not sent.',
	);
	Assert::null($handler->getLastRequest());
});


test('a redirect or an error status is a failure', function () {
	foreach ([302, 404, 500] as $status) {
		$handler = new MockHandler([new Response($status, ['Location' => 'https://evil.com/']), new Response]);
		Assert::exception(
			fn() => createUnsubscriber($handler)->unsubscribe(headers('<' . Url . '>')),
			Exception::class,
			"The unsubscribe request to news.example.com ended with HTTP status $status, so it probably did not take effect. The user has to unsubscribe by hand in Gmail.",
		);
		Assert::same(1, $handler->count()); // the second response was not asked for
	}
});


test('a failed connection does not reveal the URL', function () {
	$handler = new MockHandler([new ConnectException('Timed out for ' . Url, new Request('POST', Url))]);
	$e = Assert::exception(
		fn() => createUnsubscriber($handler)->unsubscribe(headers('<' . Url . '>')),
		Exception::class,
		'The unsubscribe request to news.example.com got no valid response, so it is not known whether it took effect.',
	);
	Assert::null($e->getPrevious());
});


test('other ways are left to the user', function () {
	$unsubscriber = createUnsubscriber(new MockHandler);
	$cases = [
		'The message offers no trustworthy one-click unsubscribing, only a link to news.example.com. The user has to unsubscribe by hand in Gmail.' => headers('<' . Url . '>', null),
		'The message offers no trustworthy one-click unsubscribing, only a link. The user has to unsubscribe by hand in Gmail.' => headers('<https://[::1]/>'),
		'The message offers unsubscribing only by sending an e-mail. The user has to do it by hand in Gmail.' => headers('<mailto:u@example.com>'),
		'The message offers no way to unsubscribe.' => [],
	];
	foreach ($cases as $message => $headers) {
		Assert::exception(fn() => $unsubscriber->unsubscribe($headers), Exception::class, $message);
	}
});


test('pathological headers are processed', function () {
	foreach (['<', '<a', '>', '<>', '<https://', '<https://a.', 'https://a.', ' ', '<mailto:'] as $fragment) {
		$value = str_repeat($fragment, 10_000);
		Assert::notSame('oneClick', findWay(headers($value))[0]);
		Assert::same('oneClick', findWay(headers($value . '> <' . Url . '>'))[0], $fragment);
	}
	foreach (['a.', 'a-', '/', '%', 'ž'] as $fragment) {
		$value = str_repeat($fragment, 10_000);
		Assert::same('link', findWay(headers("<https://$value>"))[0]);
	}
	Assert::same('oneClick', findWay(headers('<' . Url . str_repeat('/?', 10_000) . '>'))[0]);

	foreach (['(', '(a', '()', '"', '"a', 'dkim=', 'dkim ', ' ', ';', '; dkim', '(")'] as $fragment) {
		$value = str_repeat($fragment, 10_001);
		Assert::same('link', findWay(headers('<' . Url . '>', 'List-Unsubscribe=One-Click', "mx.google.com; $value"))[0]);
		Assert::same('oneClick', findWay(headers('<' . Url . '>', 'List-Unsubscribe=One-Click', "mx.google.com; dkim=pass ;$value"))[0]);
	}
});
