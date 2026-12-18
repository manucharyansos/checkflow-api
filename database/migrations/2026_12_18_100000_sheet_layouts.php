<?php
use Illuminate\Support\Facades\Schema;
return new class extends Illuminate\Database\Migrations\Migration {
    public function up(): void
    {
        Schema::create('sheet_layouts', function ($t) {
            $t->string('site', 100)->primary();
            $t->unsignedInteger('revision');
            $t->json('settings');
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('sheet_layouts'); }
};
