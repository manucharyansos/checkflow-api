<?php
use App\{Kiosk, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Hash, Route, RateLimiter};
use Illuminate\Validation\Rule;

Route::get('cards', function (Request $r) {
    $site = $r->validate(['site'=>['nullable', Rule::in(Kiosk::sites())]])['site'] ?? null;
    $cards = DB::table('kiosk_cards as c');
    if (!$site) {
        $photos = $cards->where('worker', 0)->pluck('photo', 'site');
        $rows = array_map(fn($name) => ['label'=>$name, 'photo'=>$photos[$name] ?? null], Kiosk::sites());
    } else {
        $rows = $cards->join('users as u','u.id','=','c.worker')
            ->whereColumn('u.site','c.site')->where('c.site',$site)->where('u.role','worker')
            ->whereNotNull('c.pin_hash')->orderBy('c.label')->get(['c.id','c.label','c.photo']);
    }
    return response()->json($rows)->header('Cache-Control','no-store');
})->middleware('throttle:100,1');

Route::post('pin', function (Request $r) {
    $d = $r->validate(['card'=>'required|integer','pin'=>['required','string','regex:/^[0-9]{4}$/D']]);
    $key = 'checkflow-pin:'.(int)$d['card'];
    abort_if(RateLimiter::tooManyAttempts($key, 5), 429);
    RateLimiter::hit($key, 300);
    $result = DB::transaction(function () use ($d) {
        $card = DB::table('kiosk_cards')->lockForUpdate()->find($d['card']);
        abort_unless($card && $card->pin_hash && Hash::check($d['pin'], $card->pin_hash), 401);
        $user = User::where('role','worker')->where('site',$card->site)->find($card->worker);
        abort_unless($user, 401);
        $user->tokens()->where('name','kiosk')->delete();
        return ['token'=>$user->createToken('kiosk',['kiosk'],now()->addMinutes(15))->plainTextToken];
    });
    RateLimiter::clear($key);
    return response()->json($result)->header('Cache-Control','no-store');
})->middleware('throttle:30,1');

Route::post('cards', function (Request $r) {
    abort_unless($r->user()->role === 'admin' && !Kiosk::active(),403);
    $d = $r->validate([
        'site'=>['required', Rule::in(Kiosk::sites())],
        'worker'=>'required|integer|min:0',
        'label'=>'nullable|string|max:70',
        'pin'=>['nullable','string','regex:/^[0-9]{4}$/D'],
        'photo'=>'nullable|string|max:220000',
        'remove'=>'nullable|boolean',
    ]);
    return DB::transaction(function () use ($d) {
        $key = ['site'=>$d['site'], 'worker'=>(int)$d['worker']];
        $card = DB::table('kiosk_cards')->where($key)->lockForUpdate()->first();
        $changes = [];
        if ($key['worker']) {
            $u = User::where('role','worker')->where('site',$key['site'])->lockForUpdate()->findOrFail($key['worker']);
            $u->tokens()->where('name','kiosk')->delete();
            if (empty($d['remove'])) {
                abort_unless(!empty($d['label']) && ($card?->pin_hash || isset($d['pin'])),422);
                $changes['label'] = $d['label'];
                if (isset($d['pin'])) $changes['pin_hash'] = Hash::make($d['pin']);
            }
        }
        if (!empty($d['remove'])) {
            DB::table('kiosk_cards')->where($key)->delete();
        } else {
            if (array_key_exists('photo',$d)) {
                if ($d['photo'] !== null) {
                    $bytes = base64_decode(substr($d['photo'],23),true);
                    $info = $bytes ? @getimagesizefromstring($bytes) : false;
                    abort_unless(str_starts_with($d['photo'],'data:image/jpeg;base64,') &&
                        $info && $info[2]===IMAGETYPE_JPEG && max($info[0],$info[1])<=800,422);
                }
                $changes['photo']=$d['photo'];
            }
            abort_unless($changes,422);
            DB::table('kiosk_cards')->updateOrInsert($key,$changes);
        }
        recordEvent(null,'card',$key);
        return ['ok'=>true];
    },3);
})->middleware(['auth:sanctum','throttle:60,1']);

Route::get('card-settings', function(Request $r) {
    abort_unless($r->user()->role === 'admin' && !Kiosk::active(),403);
    $d=$r->validate(['site'=>['required',Rule::in(Kiosk::sites())],'worker'=>'required|integer|min:0']);
    return response()->json(DB::table('kiosk_cards')->where($d)->selectRaw('id, label, photo, pin_hash is not null as has_pin')->first() ?? [])->header('Cache-Control','no-store');
})->middleware('auth:sanctum');

Route::get('card-list', function(Request $r) {
    abort_unless($r->user()->role === 'admin' && !Kiosk::active(),403);
    $site = $r->validate(['site'=>['required',Rule::in(Kiosk::sites())]])['site'];
    return response()->json(DB::table('kiosk_cards')->where('site',$site)
        ->selectRaw('worker, label, pin_hash is not null as has_pin, photo is not null as has_photo')->get())
        ->header('Cache-Control','no-store');
})->middleware('auth:sanctum');
