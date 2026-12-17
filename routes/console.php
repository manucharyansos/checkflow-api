<?php
use Illuminate\Support\Facades\{DB, Artisan, Schedule, Hash};
use App\User;
Artisan::command("flow:admin {email}", function () {
    $p = $this->secret("Password (8+ characters)");
    if (mb_strlen((string) $p, "UTF-8") < 8 || strlen($p) > 72) {
        throw new Exception("Password must be at least 8 characters and at most 72 bytes");
    }
    User::create([
        "name" => "Admin",
        "email" => $this->argument("email"),
        "password" => Hash::make($p),
        "role" => "admin",
    ]);
});
Artisan::command("flow:import", function () {
    foreach (
        json_decode(
            file_get_contents(database_path("forms.json")),
            true,
            512,
            JSON_THROW_ON_ERROR,
        )
        as $f
    ) {
        DB::table("forms")->insertOrIgnore([
            ...$f,
            "items" => json_encode($f["items"]),
            "deadline" => $f["phase"] == "Բացում" ? "09:00" : "18:00",
        ]);
    }
});
Artisan::command("flow:day", function () {
    foreach (DB::table("forms")->get() as $f) {
        if (!str_contains($f->days, now()->format("N"))) {
            continue;
        }
        $day = now()->toDateString();
        DB::table("runs")->insertOrIgnore([
            "form_id" => $f->id,
            "site" => $f->site,
            "phase" => $f->phase,
            "items" => $f->items,
            "day" => $day,
            "due" => $day . " " . $f->deadline,
        ]);
    }
});
Schedule::command("flow:day")->hourly();

Artisan::command("flow:setup", function () {
    if (User::where("role", "admin")->exists()) {
        return 0;
    }
    $email = trim((string) $this->ask("Administrator email"));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception("Invalid email");
    }
    return $this->call("flow:admin", ["email" => $email]);
});
