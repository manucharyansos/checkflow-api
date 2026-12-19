<?php
use Illuminate\Support\Facades\DB;
return new class extends Illuminate\Database\Migrations\Migration {
    // Kiosk PINs are now 4 digits; old 6-digit PINs can no longer be typed, so the admin sets new ones.
    public function up(): void
    {
        DB::table('kiosk_cards')->where('worker', '>', 0)->update(['pin_hash' => null]);
        DB::table('personal_access_tokens')->where('name', 'kiosk')->delete();
    }
    public function down(): void {}
};
