<?php declare(strict_types=1);

use DG\Google\{Authenticator, AuthException};
use Nette\Utils\{FileSystem, Json};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


$dir = __DIR__ . '/output/save-token-' . getmypid();
register_shutdown_function(fn() => FileSystem::delete($dir));
$save = fn(array $token) => (new ReflectionMethod(Authenticator::class, 'saveToken'))->invoke(new Authenticator([], $dir), $token);


test('the token is replaced and no temporary file is left', function () use ($dir, $save) {
	FileSystem::write("$dir/token.json", '{"access_token": "old"}');
	$save(['access_token' => 'new']);
	Assert::same(['access_token' => 'new'], Json::decode(FileSystem::read("$dir/token.json"), forceArrays: true));
	Assert::same(['token.json'], array_values(array_diff(scandir($dir), ['.', '..'])));
});


test('a file that cannot be replaced is reported and no temporary file is left', function () use ($dir, $save) {
	FileSystem::delete("$dir/token.json");
	FileSystem::write("$dir/token.json/obstacle", '');
	Assert::exception(fn() => $save(['access_token' => 'new']), AuthException::class, 'Failed to rename token file: %a%');
	Assert::same(['token.json'], array_values(array_diff(scandir($dir), ['.', '..'])));
});
