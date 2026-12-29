<?php declare(strict_types=1);

use DG\Google\Slides\McpTools;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/SlidesServer.php';


/** @return array{?string, ?string}  [revision required by the change, revision returned by the tool] */
function getRevisions(Closure $call): array
{
	$server = new SlidesServer([SlidesServer::createShape('x', 'Hello')], [['replaceAllText' => ['occurrencesChanged' => 1]]]);
	$result = $call($server->createTools());
	return [$server->updates[0]['writeControl']['requiredRevisionId'] ?? null, $result['revisionId']];
}


test('an edit computed from a read requires the revision of that read', function () {
	Assert::same(['rev1', 'rev2'], getRevisions(fn(McpTools $tools) => $tools->setShapeText('p', 'x', 'Hi')));
	Assert::same(['rev1', 'rev2'], getRevisions(fn(McpTools $tools) => $tools->formatText('p', 'x', 'Hello', bold: true)));
	Assert::same(['rev1', 'rev2'], getRevisions(fn(McpTools $tools) => $tools->insertText('p', 'x', 'Hi')));
});


test('the other edits require none', function () {
	Assert::same([null, 'rev2'], getRevisions(fn(McpTools $tools) => $tools->insertText('p', 'x', 'Hi', 0)));
	Assert::same([null, 'rev2'], getRevisions(fn(McpTools $tools) => $tools->replaceAllText('p', 'Hello', 'Hi')));
});


test('the given revision has precedence', function () {
	foreach ([
		fn(McpTools $tools) => $tools->setShapeText('p', 'x', 'Hi', revisionId: 'rev0'),
		fn(McpTools $tools) => $tools->formatText('p', 'x', 'Hello', bold: true, revisionId: 'rev0'),
		fn(McpTools $tools) => $tools->insertText('p', 'x', 'Hi', 0, 'rev0'),
		fn(McpTools $tools) => $tools->insertText('p', 'x', 'Hi', revisionId: 'rev0'),
		fn(McpTools $tools) => $tools->replaceAllText('p', 'Hello', 'Hi', revisionId: 'rev0'),
	] as $call) {
		Assert::same(['rev0', 'rev2'], getRevisions($call));
	}
});


test('nothing is changed, so there is no new revision', function () {
	Assert::same([null, null], getRevisions(fn(McpTools $tools) => $tools->setShapeText('p', 'x', 'Hello')));
	Assert::same([null, null], getRevisions(fn(McpTools $tools) => $tools->formatText('p', 'x', 'missing', bold: true)));
});
