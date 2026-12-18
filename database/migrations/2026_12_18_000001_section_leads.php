<?php
use Illuminate\Support\Facades\Schema;
return new class extends Illuminate\Database\Migrations\Migration {
    public function up(): void
    {
        Schema::create("section_leads", function ($t) {
            $t->string("site", 100)->primary();
            $t->foreignId("user_id")->unique()->constrained("users");
        });
    }
    public function down(): void
    {
        Schema::dropIfExists("section_leads");
    }
};
