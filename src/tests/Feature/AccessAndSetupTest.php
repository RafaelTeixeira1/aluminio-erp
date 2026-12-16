<?php

namespace Tests\Feature;

use App\Models\Quote;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\ProductionSeeder;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class AccessAndSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_user_cannot_login_on_web(): void
    {
        $user = User::factory()->create(['active' => false, 'password' => 'senha-correta']);

        $this->post('/login', ['email' => $user->email, 'password' => 'senha-correta'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_user_deactivated_during_session_is_logged_out(): void
    {
        $user = User::factory()->create(['active' => true, 'profile' => 'admin']);
        $this->actingAs($user)->get('/dashboard')->assertOk();

        $user->update(['active' => false]);

        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_web_login_blocks_after_five_failures(): void
    {
        $user = User::factory()->create(['active' => true, 'password' => 'senha-correta']);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'errada']);
        }

        // Mesmo com a senha certa, precisa esperar.
        $this->post('/login', ['email' => $user->email, 'password' => 'senha-correta'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->travel(61)->seconds();
        $this->post('/login', ['email' => $user->email, 'password' => 'senha-correta'])->assertRedirect('/dashboard');
    }

    public function test_financial_values_are_hidden_from_estoquista(): void
    {
        Quote::factory()->create(['subtotal' => 200, 'discount' => 0, 'total' => 200]);
        $estoquista = User::factory()->create(['active' => true, 'profile' => 'estoquista']);

        $this->actingAs($estoquista)->getJson('/api/orcamentos')->assertOk()->assertJsonPath('data.0.total', null);
        $this->getJson('/api/orcamentos/'.Quote::query()->firstOrFail()->id.'/pdf')->assertForbidden();
        $this->get('/dashboard')->assertViewHas('can_view_financial', false);
    }

    public function test_production_seeder_requires_a_strong_password_from_environment(): void
    {
        config(['app.admin.email' => 'dono@example.com', 'app.admin.password' => '12345678']);

        $this->expectException(RuntimeException::class);
        $this->seed(ProductionSeeder::class);
    }

    public function test_production_seeder_creates_only_the_admin(): void
    {
        config(['app.admin.email' => 'dono@example.com', 'app.admin.password' => 'uma-senha-bem-longa']);

        $this->artisan('db:seed-if-empty')->assertExitCode(0);

        $admin = User::query()->sole();
        $this->assertSame('admin', $admin->profile);
        $this->assertTrue(Hash::check('uma-senha-bem-longa', $admin->password));
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_container_starts_without_admin_password(): void
    {
        config(['app.admin.email' => null, 'app.admin.password' => null]);

        $this->artisan('db:seed-if-empty')->assertExitCode(0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_demo_seeder_never_runs_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);
        $this->app->make(DemoSeeder::class)->run();
    }

    public function test_demo_users_have_valid_profiles(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::query()->whereNotIn('profile', ['admin', 'vendedor', 'estoquista', 'operador'])->count());
        $this->actingAs(User::query()->where('profile', 'estoquista')->firstOrFail())->get('/estoque')->assertOk();
    }

    public function test_env_examples_can_be_parsed(): void
    {
        foreach (['.env.example', '.env.production.example'] as $file) {
            $values = Dotenv::parse((string) file_get_contents(base_path($file)));

            $this->assertSame('SD Aluminios', $values['COMPANY_NAME']);
            $this->assertContains($values['MAIL_SCHEME'] ?? 'null', ['smtp', 'smtps', 'null']);
        }
    }

    public function test_render_health_check_is_public(): void
    {
        preg_match('/healthCheckPath:\s*(\S+)/', (string) file_get_contents(base_path('../render.yaml')), $matches);

        $this->get($matches[1])->assertOk();
    }
}
