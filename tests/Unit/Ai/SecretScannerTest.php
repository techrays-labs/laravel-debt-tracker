<?php

declare(strict_types=1);

use TechRaysLabs\DebtTracker\Ai\SecretScanner;

// Token-shaped fixtures are concatenated so repository secret scanners stay quiet.
it('flags secrets', function (string $source): void {
    expect((new SecretScanner)->containsSecret('app/A.php', "<?php\n{$source}\n"))->toBeTrue();
})->with([
    'variable' => ["\$apiKey = 'abc';"],
    'array key' => ["'password' => 'x',"],
    'constant' => ["const API_KEY = 'x';"],
    'define' => ["define('SECRET', 'x');"],
    'env default' => ["env('API_KEY', 'live-x')"],
    'index assignment' => ["\$config['password'] = \"x\";"],
    'multiline' => ["'client_secret' =>\n    'x',"],
    'coalesce' => ["\$token = \$given ?? 'x';\n'secret' => env('APP_SECRET') ?: 'x',"],
    'fallback only' => ["env('DB_PASSWORD') ?: 'x'"],
    'named argument' => ["connect(password: 'x');"],
    'method call' => ["\$http->withToken('abc');"],
    'config set' => ["Config::set('services.x.secret', 'abc');"],
    'hashed literal' => ["'password' => Hash::make('letmein'),"],
    'cast' => ["\$secret = (string) 'x';"],
    'comparison' => ["if (\$password === 'letmein') {}"],
    'heredoc' => ["\$privateKey = <<<KEY\nabc\nKEY;"],
    'list value' => ["'tokens' => ['abc'],"],
    'credential' => ["\$awsCredentials = 'x';"],
    'pipe in password' => ["\$password = 'ab|cd';"],
    'very long literal' => ["\$secret = '".str_repeat('a\\\\', 200000)."';"],
    'pem' => ['$k = "-----BEGIN RSA '.'PRIVATE KEY-----";'],
    'openssh pem' => ['// -----BEGIN OPENSSH '.'PRIVATE KEY-----'],
    'aws' => ["\$id = 'AKIA".str_repeat('A', 16)."';"],
    'sk' => ["\$a = 'sk-".str_repeat('a', 24)."';"],
    'sk project' => ["\$a = 'sk-proj-".str_repeat('a', 24)."';"],
    'stripe' => ["\$a = 'sk_live_".str_repeat('a', 24)."';"],
    'github' => ["\$a = 'ghp_".str_repeat('a', 36)."';"],
    'github pat' => ["\$a = 'github_pat_".str_repeat('a', 30)."';"],
    'slack' => ["\$a = 'xoxb-".str_repeat('1', 20)."';"],
    'google' => ["\$a = 'AIza".str_repeat('a', 35)."';"],
    'jwt' => ["\$a = 'eyJ".str_repeat('a', 10).'.eyJ'.str_repeat('b', 10).".sig';"],
    'app key' => ["\$a = 'base64:".str_repeat('a', 43)."=';"],
    'bearer' => ["\$h = 'Authorization: Bearer ".str_repeat('a', 30)."';"],
    'url credentials' => ["\$dsn = 'https://u:p@host';"],
    'url password only' => ["\$dsn = 'redis://:p@host';"],
]);

it('passes clean code', function (string $source): void {
    expect((new SecretScanner)->containsSecret('app/A.php', "<?php\n{$source}\n"))->toBeFalse();
})->with([
    'request input' => ["\$password = \$request->input('password');"],
    'env lookup' => ["env('API_KEY')"],
    'validation' => ["'password' => 'required|min:8',"],
    'validation array' => ["'password' => ['required', 'string'],"],
    'empty literal' => ["\$token = '';"],
    'plain url' => ["\$u = 'https://host/path?mail=a@b.test';"],
    'word ending in sk' => ["\$c = 'task-".str_repeat('a', 24)."';"],
    'ordinary code' => ["public function handle(): void { \$this->name = 'x'; }"],
]);

it('flags env files by name', function (string $path): void {
    expect((new SecretScanner)->containsSecret($path, ''))->toBeTrue();
})->with(['.env', '/p/.env.example', 'config/.ENV.local', 'deploy\\.env', 'docker/production.env']);
