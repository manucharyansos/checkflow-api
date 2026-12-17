<?php
use Illuminate\Support\Facades\Schema;
return new class extends Illuminate\Database\Migrations\Migration {
    function up()
    {
        Schema::create("users", function ($t) {
            $t->id();
            $t->string("name");
            $t->string("email")->unique();
            $t->string("password");
            $t->string("role");
            $t->string("site")->nullable();
            $t->timestamps();
        });
        Schema::create("forms", function ($t) {
            $t->id();
            $t->string("site", 100);
            $t->string("phase", 50);
            $t->json("items");
            $t->string("days")->default("12345");
            $t->string("deadline");
            $t->unique(["site", "phase"]);
        });
        Schema::create("runs", function ($t) {
            $t->id();
            $t->date("day");
            $t->foreignId("form_id")->constrained();
            $t->unique(["form_id", "day"]);
            $t->string("site");
            $t->string("phase");
            $t->json("items");
            $t->dateTime("due");
            $t->string("status")->default("pending");
            $t->json("answers")->nullable();
            $t->foreignId("author")->nullable()->references("id")->on("users");
            $t->dateTime("submitted")->nullable();
            $t->text("feedback")->nullable();
            $t->integer("version")->default(0);
        });
        Schema::create("issues", function ($t) {
            $t->id();
            $t->foreignId("run_id")->constrained();
            $t->text("question");
            $t->text("note");
            $t->string("status")->default("open");
            $t->string("owner")->nullable();
            $t->text("resolution")->nullable();
            $t->timestamps();
        });
        Schema::create("events", function ($t) {
            $t->id();
            $t->foreignId("user_id")->constrained();
            $t->foreignId("run_id")->nullable()->constrained();
            $t->string("action");
            $t->json("payload");
            $t->dateTime("at");
        });
    }
};
