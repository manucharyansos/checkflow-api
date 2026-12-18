<?php
use Illuminate\Support\Facades\Schema;

return new class extends Illuminate\Database\Migrations\Migration {
    public function up(): void
    {
        Schema::create('item_photos', function ($t) {
            $t->id();
            $t->foreignId('form_id')->constrained('forms')->cascadeOnDelete();
            $t->char('item_hash',64);
            $t->mediumText('photo');
            $t->unique(['form_id','item_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_photos');
    }
};
