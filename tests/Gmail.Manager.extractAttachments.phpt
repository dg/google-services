<?php declare(strict_types=1);

use DG\Google\Gmail\Manager;
use Google\Service\Gmail\{Message, MessagePart};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


/** @return list<string>  names of the attachments the message is reported to have */
function getAttachments(string $html, array ...$parts): array
{
	$manager = (new ReflectionClass(Manager::class))->newInstanceWithoutConstructor();
	$message = (new ReflectionMethod(Manager::class, 'parseMessage'))->invoke($manager, new Message([
		'id' => 'm1',
		'internalDate' => '1700000000000',
		'snippet' => '',
		'payload' => new MessagePart([
			'mimeType' => 'multipart/mixed',
			'headers' => [],
			'parts' => [
				['mimeType' => 'text/html', 'headers' => [], 'body' => ['data' => rtrim(strtr(base64_encode($html), '+/', '-_'), '=')]],
				...$parts,
			],
		]),
	]));
	return array_column($message->attachments, 'filename');
}


function createPart(string $filename, string $disposition, ?string $contentId = null): array
{
	return [
		'mimeType' => 'application/octet-stream',
		'filename' => $filename,
		'headers' => [
			['name' => 'Content-Disposition', 'value' => "$disposition; filename=\"$filename\""],
			...($contentId === null ? [] : [['name' => 'Content-ID', 'value' => $contentId]]),
		],
		'body' => ['attachmentId' => "id-$filename", 'size' => 100],
	];
}


test('an image displayed by the HTML body is not an attachment', function () {
	Assert::same(['invoice.pdf'], getAttachments(
		'Hello <img src="cid:logo@host">',
		createPart('logo.png', 'inline', '<logo@host>'),
		createPart('invoice.pdf', 'attachment'),
	));
});


test('an inline part the HTML body does not display is an attachment', function () {
	Assert::same(['invoice.pdf', 'photo.jpg'], getAttachments(
		'Hello',
		createPart('invoice.pdf', 'inline'),
		createPart('photo.jpg', 'INLINE', '<photo@host>'),
	));
});
