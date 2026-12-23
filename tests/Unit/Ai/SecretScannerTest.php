<?php

declare(strict_types=1);

use PhpParser\ParserFactory;
use TechRaysLabs\DebtTracker\Ai\SecretScanner;

/** Fixtures must be valid PHP: an unparsable file is refused whatever it holds. */
function scanSnippet(string $source): bool
{
    $file = "<?php\n{$source}\n";
    (new ParserFactory)->createForHostVersion()->parse($file);

    return (new SecretScanner)->containsSecret('app/A.php', $file);
}

// Token-shaped fixtures are concatenated so repository secret scanners stay quiet.
it('flags secrets', function (string $source): void {
    expect(scanSnippet($source))->toBeTrue();
})->with([
    'variable' => ["\$apiKey = 'abc';"],
    'array key' => ["return ['password' => 'x'];"],
    'constant' => ["const API_KEY = 'x';"],
    'define' => ["define('SECRET', 'x');"],
    'env default' => ["env('API_KEY', 'live-x');"],
    'index assignment' => ["\$config['password'] = \"x\";"],
    'multiline' => ["return ['client_secret' =>\n    'x'];"],
    'coalesce variable' => ["\$token = \$given ?? 'x';"],
    'coalesce env' => ["return ['secret' => env('APP_SECRET') ?: 'x'];"],
    'coalesce call' => ["\$token = foo(\$a) ?? 'x';"],
    'fallback only' => ["env('DB_PASSWORD') ?: 'x';"],
    'named argument' => ["connect(password: 'x');"],
    'method call' => ["\$http->withToken('abc');"],
    'config set' => ["Config::set('services.x.secret', 'abc');"],
    'comparison' => ["if (\$password === 'letmein') {}"],
    'heredoc' => ["\$privateKey = <<<KEY\nabc\nKEY;"],
    'list value' => ["return ['tokens' => ['abc']];"],
    'credential' => ["\$awsCredentials = 'x';"],
    'hashed literal' => ["return ['password' => Hash::make('letmein')];"],
    'cast' => ["\$secret = (string) 'x';"],
    'pipe in password' => ["\$password = 'ab|cd';"],
    'very long literal' => ["\$secret = '".str_repeat('a\\\\', 200000)."';"],
    'ternary' => ["\$password = \$x ? 'hunter2' : null;"],
    'ternary value' => ["return ['password' => app()->isLocal() ? 'hunter2' : env('P')];"],
    'concat empty' => ["\$password = '' . 'hunter2';"],
    'concat variable' => ["\$apiKey = \$prefix . 'live123';"],
    'trim' => ["return ['password' => trim('hunter2')];"],
    'base64_decode' => ["return ['secret' => base64_decode('aHVudGVyMg==')];"],
    'strrev' => ["\$token = strrev('abcdef');"],
    'hex2bin' => ["\$secret = hex2bin('abcd');"],
    'sprintf' => ["\$secret = sprintf('%s', 'hunter2');"],
    'encrypt wrap' => ["\$token = encrypt(trim('abc'));"],
    'config default' => ["return ['api_key' => config('x.y', 'live-x')];"],
    'env named default' => ["env('API_KEY', default: 'live-x');"],
    'env named both' => ["env(default: 'live-x', key: 'API_KEY');"],
    'env short name' => ["return ['password' => env('DB_PASS', 'x')];"],
    'env short name alone' => ["env('DB_PASS', 'x');"],
    'define short name' => ["define('DB_PASS', 'x');"],
    'pass variable' => ["\$pass = 'x';"],
    'camel pass' => ["\$dbPass = 'x';"],
    'signing key' => ["\$signingKey = 'abc';"],
    'encryption key' => ["return ['encryption_key' => 'abc'];"],
    'auth key' => ["return ['auth_key' => 'abc'];"],
    'app key' => ["return ['app.key' => 'abc'];"],
    'integer password' => ["return ['password' => 123456];"],
    'integer env' => ["env('DB_PASSWORD', 123456);"],
    'comment between' => ["return ['password' => /* x */ 'hunter2'];"],
    'match' => ["\$token = match (true) { default => 'x' };"],
    'arrow' => ["return ['secret' => fn () => 'x'];"],
    'typed property' => ["class A { private ?string \$apiKey = 'x'; }"],
    'promoted param' => ["class A { function __construct(private string \$pass = 'x') {} }"],
    'typed constant' => ["class A { const string DB_PASS = 'x'; }"],
    'comment assignment' => ['# DB_PASSWORD=hunter2'],
    'comment prose' => ['// password: hunter2'],
    'pass in comment' => ['// DB_PASS=hunter2'],
    'string assignment' => ["putenv('DB_PASSWORD=hunter2');"],
    'heredoc env' => ["\$x = <<<E\nDB_PASSWORD=hunter2\nE;"],
    'dsn' => ["\$dsn = 'mysql:host=x;user=root;password=hunter2';"],
    'dsn quoted' => ["pg_connect(\"host=x password='hunter2'\");"],
    'json string' => ["\$j = '{\"password\":\"hunter2\"}';"],
    'json escaped' => ['$j = "{\"password\":\"hunter2\"}";'],
    'json number' => ["\$j = '{\"api_key\": 12345}';"],
    'pem' => ['$k = "-----BEGIN RSA '.'PRIVATE KEY-----";'],
    'openssh pem' => ['// -----BEGIN OPENSSH '.'PRIVATE KEY-----'],
    'aws' => ["\$id = 'AKIA".str_repeat('A', 16)."';"],
    'sk' => ["\$a = 'sk-".str_repeat('a', 24)."';"],
    'sk project' => ["\$a = 'sk-proj-".str_repeat('a', 24)."';"],
    'stripe' => ["\$a = 'sk_live_".str_repeat('a', 24)."';"],
    'github' => ["\$a = 'ghp_".str_repeat('a', 36)."';"],
    'github pat' => ["\$a = 'github_pat_".str_repeat('a', 30)."';"],
    'slack' => ["\$a = 'xoxb-".str_repeat('1', 20)."';"],
    'slack webhook' => ["\$a = 'https://hooks.slack.com/".'services/T00000000/B00000000/'.str_repeat('X', 24)."';"],
    'sendgrid' => ["\$a = 'SG.".str_repeat('a', 22).'.'.str_repeat('b', 43)."';"],
    'npm' => ["\$a = 'npm_".str_repeat('a', 36)."';"],
    'google' => ["\$a = 'AIza".str_repeat('a', 35)."';"],
    'jwt' => ["\$a = 'eyJ".str_repeat('a', 10).'.eyJ'.str_repeat('b', 10).".sig';"],
    'laravel key' => ["\$a = 'base64:".str_repeat('a', 43)."=';"],
    'bearer' => ["\$h = 'Authorization: Bearer ".str_repeat('a', 30)."';"],
    'basic' => ["\$h = 'Authorization: Basic dXNlcjpodW50ZXIy';"],
    'basic array' => ["return ['Authorization' => 'Basic dXNlcjpodW50ZXIy'];"],
    'url credentials' => ["\$dsn = 'https://u:p@host';"],
    'url password only' => ["\$dsn = 'redis://:p@host';"],
    'url key only' => ["\$dsn = 'https://abcdef123456@o1.ingest.example.test/1';"],
]);

it('refuses a file it cannot parse', function (): void {
    expect((new SecretScanner)->containsSecret('app/A.php', '<?php function ('))->toBeTrue();
});

it('passes clean code', function (string $source): void {
    expect(scanSnippet($source))->toBeFalse();
})->with([
    'request input' => ["\$password = \$request->input('password');"],
    'env lookup' => ["env('API_KEY');"],
    'validation' => ["return ['password' => 'required|min:8'];"],
    'validation array' => ["return ['password' => ['required', 'string']];"],
    'current password' => ["return ['password' => 'current_password'];"],
    'current password list' => ["return ['password' => ['required', 'current_password']];"],
    'exists rule' => ["return ['token' => 'exists:users,token'];"],
    'hashed cast' => ["return ['password' => 'hashed'];"],
    'encrypted casts' => ["return ['token' => 'encrypted', 'secret' => 'encrypted:array'];"],
    'hidden list' => ["class A { protected \$hidden = ['password', 'remember_token']; }"],
    'only' => ["\$request->only('email', 'password');"],
    'empty literal' => ["\$token = '';"],
    'password timeout' => ["return ['password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800), 'max_tokens' => 16000];"],
    'placeholders' => ["\$q = 'password=? token=:token secret={secret} api_key=%s password=\$x';"],
    'plain url' => ["\$u = 'https://host/path?mail=a@b.test';"],
    'word ending in sk' => ["\$c = 'task-".str_repeat('a', 24)."';"],
    'ordinary code' => ["class A { public function handle(): void { \$this->name = 'x'; } }"],
]);

it('passes the stock Laravel user model', function (): void {
    $user = <<<'PHP'
    <?php

    namespace App\Models;

    use Illuminate\Database\Eloquent\Attributes\Fillable;
    use Illuminate\Database\Eloquent\Attributes\Hidden;
    use Illuminate\Database\Eloquent\Factories\HasFactory;
    use Illuminate\Foundation\Auth\User as Authenticatable;
    use Illuminate\Notifications\Notifiable;

    #[Fillable(['name', 'email', 'password'])]
    #[Hidden(['password', 'remember_token'])]
    class User extends Authenticatable
    {
        use HasFactory, Notifiable;

        protected $fillable = ['name', 'email', 'password'];

        protected $hidden = [
            'password',
            'remember_token',
        ];

        protected function casts(): array
        {
            return [
                'email_verified_at' => 'datetime',
                'password' => 'hashed',
            ];
        }
    }
    PHP;

    expect((new SecretScanner)->containsSecret('app/Models/User.php', $user))->toBeFalse();
});

it('flags env files by name', function (string $path): void {
    expect((new SecretScanner)->containsSecret($path, ''))->toBeTrue();
})->with(['.env', '/p/.env.example', 'config/.ENV.local', 'deploy\\.env', 'docker/production.env', '.envrc', 'env', 'env.production', 'app.env.local']);

it('allows files that only mention env', function (string $path): void {
    expect((new SecretScanner)->containsSecret($path, ''))->toBeFalse();
})->with(['env.php', 'app/Env.php', 'app/Environment.php', 'dotenv.php']);
