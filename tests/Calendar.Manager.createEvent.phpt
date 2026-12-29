<?php declare(strict_types=1);

use DG\Google\Calendar\{Event, Manager};
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


/** @return list<array{string, string, array<string, mixed>}>  method, query and body of each request sent */
function create(Closure $setup): array
{
	$sent = [];
	$client = new Google\Client;
	$client->setHttpClient(new HttpClient([
		'handler' => function (RequestInterface $request) use (&$sent) {
			$sent[] = [$request->getMethod(), $request->getUri()->getQuery(), json_decode((string) $request->getBody(), associative: true)];
			return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{"id": "event"}'));
		},
	]));
	$event = new Event('Meeting', new DateTimeImmutable('2027-06-10T09:00:00+02:00'), new DateTimeImmutable('2027-06-10T10:00:00+02:00'));
	$setup($event);
	Assert::same('event', (new Manager($client))->createEvent($event)->getId());
	return $sent;
}


test('a plain event asks for no conference', function () {
	Assert::equal([['POST', '', [
		'summary' => 'Meeting',
		'start' => ['dateTime' => '2027-06-10T09:00:00+02:00'],
		'end' => ['dateTime' => '2027-06-10T10:00:00+02:00'],
		'guestsCanInviteOthers' => false,
		'guestsCanSeeOtherGuests' => false,
	]]], create(fn() => null));
});


test('an event with a Meet link is created by a single request', function () {
	$sent = create(fn(Event $event) => $event->createMeeting = true);
	Assert::count(1, $sent);
	[$method, $query, $body] = $sent[0];
	Assert::same(['POST', 'conferenceDataVersion=1'], [$method, $query]);
	Assert::same(['type' => 'hangoutsMeet'], $body['conferenceData']['createRequest']['conferenceSolutionKey']);
	Assert::match('%h%', $body['conferenceData']['createRequest']['requestId']);
});
