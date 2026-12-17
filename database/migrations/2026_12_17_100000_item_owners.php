<?php
use Illuminate\Support\Facades\Schema;
return new class extends Illuminate\Database\Migrations\Migration {
    public function up(): void
    {
        Schema::table("forms", function ($t) {
            $t->json("owners")->nullable();
            $t->unsignedInteger("revision")->default(0);
        });
        Schema::table("runs", function ($t) {
            // Zero is the management-only queue, including legacy records.
            $t->unsignedBigInteger("assignee")->default(0)->index();
        });
        Schema::table(
            "runs",
            fn($t) => $t->unique(["form_id", "day", "assignee"]),
        );
        Schema::table("runs", fn($t) => $t->dropUnique(["form_id", "day"]));
    }
};
