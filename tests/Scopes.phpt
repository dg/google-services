<?php declare(strict_types=1);

use DG\Google\{Authenticator, AuthException, Scopes, ToolSelection};
use Google\Service\{Drive, Gmail, Meet};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/../demo/bootstrap.php';

putenv('GOOGLE_TOKEN_DIR=' . __DIR__ . '/nonexistent');

const StoredToken = ['scope' => Gmail::GMAIL_MODIFY
	. ' https://www.googleapis.com/auth/calendar https://www.googleapis.com/auth/presentations '
	. Drive::DRIVE . ' ' . Meet::MEETINGS_SPACE_CREATED];


/** @return string[] */
function getScopes(Authenticator $authenticator): array
{
	return (new ReflectionProperty($authenticator, 'scopes'))->getValue($authenticator);
}


function assertGranted(Authenticator $authenticator): void
{
	(new ReflectionMethod($authenticator, 'assertScopesGranted'))->invoke($authenticator, StoredToken);
}


test('the server and the projects sharing the token do not require the optional scope', function () {
	$tools = ToolSelection::discover();
	Assert::same([], array_diff_key(Scopes::Optional, $tools));
	Assert::same([], array_intersect(Scopes::forServices(ToolSelection::getServices($tools)), Scopes::Optional));
	Assert::noError(fn() => assertGranted(new Authenticator(
		[...array_values(Scopes::Services), Drive::DRIVE, Meet::MEETINGS_SPACE_CREATED],
		'',
	)));
	Assert::noError(fn() => assertGranted(createAuthenticator()));
});


test('the authorization asks for the optional scope', function () {
	Assert::contains(Gmail::GMAIL_SETTINGS_BASIC, getScopes(createAuthenticator(withOptional: true)));
	Assert::exception(
		fn() => assertGranted(createAuthenticator(withOptional: true)),
		AuthException::class,
		'The stored token is missing required scope(s): https://www.googleapis.com/auth/gmail.settings.basic.%a%',
	);
});


test('the optional scope follows the enabled tools', function () {
	Assert::same(
		[Gmail::GMAIL_SETTINGS_BASIC],
		Scopes::optionalForTools(['gmail_create_filter', 'gmail_delete_filter', 'gmail_get_thread']),
	);
	Assert::same([], Scopes::optionalForTools(['gmail_list_filters']));

	putenv('GOOGLE_TOOLS=gmail:read');
	Assert::same([Gmail::GMAIL_MODIFY], getScopes(createAuthenticator(withOptional: true)));
	putenv('GOOGLE_TOOLS=gmail');
	Assert::same([Gmail::GMAIL_MODIFY, Gmail::GMAIL_SETTINGS_BASIC], getScopes(createAuthenticator(withOptional: true)));
	putenv('GOOGLE_TOOLS');
});
