<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Cria apenas o primeiro administrador, com a senha vinda do ambiente.
 * Dados de exemplo ficam no DemoSeeder.
 */
class ProductionSeeder extends Seeder
{
    public const MIN_PASSWORD_LENGTH = 12;

    public function run(): void
    {
        if (User::query()->exists()) {
            return;
        }

        $email = (string) config('app.admin.email');
        $password = (string) config('app.admin.password');

        if ($email === '' || strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException('Defina ADMIN_EMAIL e ADMIN_PASSWORD (minimo '.self::MIN_PASSWORD_LENGTH.' caracteres) para criar o administrador.');
        }

        User::query()->create([
            'name' => (string) config('app.admin.name'),
            'email' => $email,
            'password' => $password,
            'profile' => 'admin',
            'active' => true,
        ]);
    }
}
