<?php
use Illuminate\Support\Facades\Schema;
return new class extends Illuminate\Database\Migrations\Migration {
    // Critical checklist items, stored by their text (JSON array of strings).
    // A "No" on such an item is shown in red as "work must not start".
    public function up(): void
    {
        if (!Schema::hasColumn("forms", "critical")) {
            Schema::table("forms", function ($t) {
                $t->json("critical")->nullable();
            });
        }
    }
    public function down(): void
    {
        if (Schema::hasColumn("forms", "critical")) {
            Schema::table("forms", function ($t) {
                $t->dropColumn("critical");
            });
        }
    }
};
