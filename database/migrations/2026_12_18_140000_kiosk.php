<?php
use Illuminate\Support\Facades\Schema;
return new class extends Illuminate\Database\Migrations\Migration {
    public function up(): void
    {
        Schema::create('kiosk_cards', function ($t) {
            $t->id();
            $t->string('site', 100);
            $t->unsignedBigInteger('worker')->default(0);
            $t->string('label', 70)->nullable();
            $t->string('pin_hash')->nullable();
            $t->mediumText('photo')->nullable();
            $t->unique(['site', 'worker']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('kiosk_cards');
    }
};
