<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\User;
use App\Support\ImageDataUri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Testes de regressão da auditoria de segurança.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_MARK = 'SEGREDO_QUE_NAO_PODE_VAZAR_93817';

    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            File::delete($path);
        }

        parent::tearDown();
    }

    // ---- CRITICAL: imagem do orçamento não pode ler arquivos do servidor ----

    public function test_quote_print_does_not_leak_files_outside_image_folders(): void
    {
        $secret = base_path('bootstrap/cache/zz-security-test.php');
        $content = '<?php return "'.self::SECRET_MARK.'";';
        File::put($secret, $content);
        $this->cleanup[] = $secret;

        $vendedor = User::factory()->create(['profile' => 'vendedor', 'active' => true]);
        $quote = $this->quoteWithItemImage($vendedor, '../bootstrap/cache/zz-security-test.php');

        $response = $this->actingAs($vendedor)->get(route('quotes.printPreview', $quote));

        $response->assertOk();
        $this->assertStringNotContainsString(base64_encode($content), $response->getContent());
        $this->assertStringNotContainsString(self::SECRET_MARK, $response->getContent());
    }

    public function test_image_resolver_rejects_traversal_and_non_images(): void
    {
        foreach (['../.env', '/../.env', 'storage/../../.env', '..%2F.env', 'index.php', '/etc/passwd', 'images/../index.php'] as $path) {
            $this->assertNull(ImageDataUri::resolve($path), $path);
        }

        $this->assertNull(ImageDataUri::resolve('data:image/svg+xml;base64,PHN2Zz48L3N2Zz4='));
        $this->assertNull(ImageDataUri::resolve('data:text/html;base64,PGgxPg=='));
    }

    public function test_image_resolver_keeps_legitimate_images(): void
    {
        $dataUri = 'data:image/png;base64,'.self::PNG_1PX;
        $this->assertSame($dataUri, ImageDataUri::resolve($dataUri));

        $dir = public_path('images');
        File::ensureDirectoryExists($dir);
        $file = $dir.'/zz-security-test.png';
        File::put($file, base64_decode(self::PNG_1PX));
        $this->cleanup[] = $file;

        $this->assertSame($dataUri, ImageDataUri::resolve('images/zz-security-test.png'));
        $this->assertSame($dataUri, ImageDataUri::resolve('/images/zz-security-test.png'));
        $this->assertSame($dataUri, ImageDataUri::resolve('https://erp.exemplo.com/images/zz-security-test.png'));
    }

    // ---- Tokens da API ----

    public function test_new_api_token_has_expiration_and_old_tokens_expire_by_creation_date(): void
    {
        $user = User::factory()->create(['profile' => 'admin', 'active' => true]);

        $issued = ApiToken::issueForUser($user, 'tests');
        $this->assertNotNull($issued['token']->expires_at);
        $this->assertTrue($issued['token']->expires_at->isFuture());

        $legacy = ApiToken::issueForUser($user, 'legacy');
        $legacy['token']->forceFill(['expires_at' => null, 'created_at' => now()->subDays(ApiToken::ttlDays() + 1)])->save();

        $this->getJson('/api/usuarios', ['Authorization' => 'Bearer '.$legacy['plainTextToken']])->assertUnauthorized();
        $this->getJson('/api/usuarios', ['Authorization' => 'Bearer '.$issued['plainTextToken']])->assertOk();
    }

    public function test_password_change_and_deactivation_revoke_api_tokens(): void
    {
        $user = User::factory()->create(['profile' => 'admin', 'active' => true]);

        ApiToken::issueForUser($user, 'a');
        $user->update(['password' => 'OutraSenha2026x']);
        $this->assertSame(0, ApiToken::query()->where('user_id', $user->id)->count());

        ApiToken::issueForUser($user, 'b');
        $user->update(['name' => 'Só o nome']);
        $this->assertSame(1, ApiToken::query()->where('user_id', $user->id)->count());

        $user->update(['active' => false]);
        $this->assertSame(0, ApiToken::query()->where('user_id', $user->id)->count());
    }

    // ---- Senhas e perfil ----

    public function test_new_passwords_need_twelve_characters_with_letters_and_numbers(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);
        $headers = ['Authorization' => 'Bearer '.ApiToken::issueForUser($admin, 't')['plainTextToken']];

        foreach (['curta12', 'somenteletrasaqui', '123456789012345'] as $weak) {
            $this->postJson('/api/usuarios', [
                'name' => 'Fraca', 'email' => 'fraca@example.com', 'password' => $weak, 'profile' => 'vendedor', 'active' => true,
            ], $headers)->assertStatus(422)->assertJsonValidationErrors('password');
        }

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Web', 'email' => 'web@example.com', 'password' => 'abc12345', 'profile' => 'vendedor', 'active' => 1,
        ])->assertSessionHasErrors('password');
    }

    public function test_profile_email_change_requires_current_password(): void
    {
        $user = User::factory()->create(['profile' => 'vendedor', 'active' => true, 'email' => 'antigo@example.com', 'password' => 'SenhaAtual2026x']);

        $this->actingAs($user)->put(route('profile.update'), ['name' => $user->name, 'email' => 'novo@example.com'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame('antigo@example.com', $user->fresh()->email);

        $this->actingAs($user)->put(route('profile.update'), ['name' => 'Nome Novo', 'email' => 'antigo@example.com'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Nome Novo', $user->fresh()->name);

        $this->actingAs($user)->put(route('profile.update'), [
            'name' => 'Nome Novo', 'email' => 'novo@example.com', 'current_password' => 'SenhaAtual2026x',
        ])->assertSessionHasNoErrors();
        $this->assertSame('novo@example.com', $user->fresh()->email);
    }

    public function test_profile_new_password_must_be_strong(): void
    {
        $user = User::factory()->create(['profile' => 'vendedor', 'active' => true, 'password' => 'SenhaAtual2026x']);

        $this->actingAs($user)->put(route('profile.update'), [
            'name' => $user->name, 'email' => $user->email, 'current_password' => 'SenhaAtual2026x',
            'new_password' => 'abc123', 'new_password_confirmation' => 'abc123',
        ])->assertSessionHasErrors('new_password');

        $this->assertTrue(Hash::check('SenhaAtual2026x', (string) $user->fresh()->password));
    }

    // ---- Limites de uso ----

    public function test_quote_email_is_rate_limited(): void
    {
        $vendedor = User::factory()->create(['profile' => 'vendedor', 'active' => true]);
        $quote = $this->quoteWithItemImage($vendedor, null);
        RateLimiter::clear('quote-emails:'.$vendedor->id);

        for ($i = 0; $i < 5; $i++) {
            $this->assertNotSame(429, $this->actingAs($vendedor)->post(route('quotes.sendEmail', $quote), [])->getStatusCode());
        }

        $this->actingAs($vendedor)->post(route('quotes.sendEmail', $quote), [])->assertStatus(429);
    }

    public function test_exports_are_rate_limited_per_user(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($admin)->get(route('sales.exportCsv'))->assertOk();
        }

        $this->actingAs($admin)->get(route('sales.exportCsv'))->assertStatus(429);
    }

    // ---- Cabeçalhos e logs ----

    public function test_security_headers_are_sent(): void
    {
        $response = $this->get('/login');

        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertNotNull($response->headers->get('Permissions-Policy'));
    }

    public function test_client_request_id_is_sanitized(): void
    {
        $admin = User::factory()->create(['profile' => 'admin', 'active' => true]);
        $headers = ['Authorization' => 'Bearer '.ApiToken::issueForUser($admin, 't')['plainTextToken']];

        $bad = $this->getJson('/api/usuarios', $headers + ['X-Request-Id' => "abc\nFAKE LOG LINE"]);
        $this->assertMatchesRegularExpression('/^req_[a-f0-9]{16}$/', (string) $bad->headers->get('X-Request-Id'));

        $good = $this->getJson('/api/usuarios', $headers + ['X-Request-Id' => 'meu-id_123']);
        $this->assertSame('meu-id_123', $good->headers->get('X-Request-Id'));
    }

    private function quoteWithItemImage(User $user, ?string $image): Quote
    {
        $client = Client::query()->create(['name' => 'Cliente Seguranca', 'phone' => '11999999999', 'email' => 'cliente@example.com']);

        $quote = Quote::query()->create([
            'client_id' => $client->id,
            'created_by_user_id' => $user->id,
            'status' => 'aberto',
            'subtotal' => 100,
            'discount' => 0,
            'total' => 100,
            'valid_until' => now()->addDays(10),
        ]);

        QuoteItem::query()->create([
            'quote_id' => $quote->id,
            'item_name' => 'Janela',
            'item_type' => 'produto',
            'quantity' => 1,
            'unit_price' => 100,
            'line_total' => 100,
            'metadata' => $image === null ? null : ['image' => $image],
        ]);

        return $quote;
    }
}
