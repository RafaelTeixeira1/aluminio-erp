<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // O seeder antigo gravava "estoque", que nenhum middleware reconhece.
        DB::table('users')->where('profile', 'estoque')->update(['profile' => 'estoquista']);
    }

    public function down(): void
    {
        // Sem volta: "estoque" nunca foi um perfil valido.
    }
};
