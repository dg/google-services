<?php declare(strict_types=1);

use DG\Google\Slides\Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Mcp\Schema\Content\ImageContent;
use Psr\Http\Message\RequestInterface;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/SlidesServer.php';


function createServer(Closure $download): SlidesServer
{
	$server = new SlidesServer([]);
	$server->overrides = [
		'/v1/presentations/p/pages/s1/thumbnail' => function (RequestInterface $request) {
			Assert::same('Bearer token', $request->getHeaderLine('Authorization'));
			Assert::same('thumbnailProperties.thumbnailSize=LARGE', $request->getUri()->getQuery());
			return SlidesServer::json(['contentUrl' => 'https://images.example.com/secret']);
		},
		'/secret' => $download,
	];
	return $server;
}


test('the image is downloaded without the token and returned with the mark of untrusted content', function () {
	$server = createServer(function (RequestInterface $request) {
		Assert::same('images.example.com', $request->getUri()->getHost());
		Assert::false($request->hasHeader('Authorization'));
		return new Response(200, ['Content-Type' => 'image/png'], 'PNG content');
	});
	[$info, $image] = $server->createTools()->getThumbnail('p', 's1', 'LARGE');
	Assert::same(['untrustedContent' => true, 'slideObjectId' => 's1'], $info);
	Assert::type(ImageContent::class, $image);
	Assert::same(['PNG content', 'image/png'], [base64_decode($image->data, strict: true), $image->mimeType]);
});


test('the URL is not disclosed by a failure', function () {
	$server = createServer(fn() => new Response(403));
	$e = Assert::exception(
		fn() => $server->createTools()->getThumbnail('p', 's1', 'LARGE'),
		Exception::class,
		'The image of the slide could not be downloaded, the server responded with HTTP status 403.',
	);
	Assert::null($e->getPrevious());

	$server = createServer(fn(RequestInterface $request) => throw new ConnectException("Failed: {$request->getUri()}", $request));
	$e = Assert::exception(
		fn() => $server->createTools()->getThumbnail('p', 's1', 'LARGE'),
		Exception::class,
		'The image of the slide could not be downloaded, the server did not respond.',
	);
	Assert::null($e->getPrevious());
});
