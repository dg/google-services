<?php declare(strict_types=1);

// Works both in a standalone clone and in vendor/dg/google-services of another project.
require is_file(__DIR__ . '/../vendor/autoload.php')
	? __DIR__ . '/../vendor/autoload.php'
	: __DIR__ . '/../../../autoload.php';


/**
 * With GOOGLE_TOOLS set, the token covers just the services those rules enable (and lands in
 * GOOGLE_TOKEN_DIR), e.g. a Slides-only token for a server that must never reach the mailbox.
 * The optional scopes (see DG\Google\Scopes) are asked for, but the scripts here work without them.
 */
function createAuthenticator(bool $withOptional = false): DG\Google\Authenticator
{
	$tokenDir = getenv('GOOGLE_TOKEN_DIR') ?: __DIR__ . '/tokens';
	$rules = getenv('GOOGLE_TOOLS') ?: null;
	if ($rules !== null) {
		$tools = DG\Google\ToolSelection::select($rules, DG\Google\ToolSelection::discover());
		return new DG\Google\Authenticator([
			...DG\Google\Scopes::forServices(DG\Google\ToolSelection::getServices($tools)),
			...($withOptional ? DG\Google\Scopes::optionalForTools(array_keys($tools)) : []),
		], $tokenDir);
	}

	// all the server's scopes (see DG\Google\Scopes) plus the extra ones the demo scripts here use
	return new DG\Google\Authenticator([
		...array_values(DG\Google\Scopes::Services),
		...($withOptional ? array_unique(array_values(DG\Google\Scopes::Optional)) : []),
		Google\Service\Drive::DRIVE,
		Google\Service\Meet::MEETINGS_SPACE_CREATED,
		// ...
	], $tokenDir);
}


function googleAuthenticate(bool $requireOptional = false): Google\Client
{
	try {
		return createAuthenticator($requireOptional)->authenticate();
	} catch (RuntimeException) {
		$url = createAuthenticator(withOptional: true)->getAuthUrl();
		header('Location: ' . $url);
		echo $url;
		exit;
	}
}
