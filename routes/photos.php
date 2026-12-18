<?php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Route};

// A run contains a subset of the form. Its local offsets can differ after reassignment.
function inspectionPhotos(int $form, array $items): array
{
    $hashes = array_map(fn($item)=>hash('sha256',$item), $items);
    $pictures = DB::table('item_photos')->where('form_id',$form)
        ->whereIn('item_hash',$hashes)->pluck('photo','item_hash');
    return array_map(fn($hash)=>$pictures[$hash] ?? null, $hashes);
}

Route::get('forms/{id}/photos', function (int $id) {
    abort_unless(auth()->user()->role === 'admin',403);
    $form = DB::table('forms')->where("id",$id)->firstOrFail();
    return response()->json([
        'revision'=>$form->revision,
        'photos'=>inspectionPhotos($id,json_decode($form->items)),
    ])->header('Cache-Control','no-store');
});

Route::post('forms/{id}/photos', function (Request $r, int $id) {
    abort_unless(auth()->user()->role === 'admin',403);
    $data = $r->validate([
        'revision'=>'required|integer|min:0',
        'item'=>'required|string|max:500',
        'photo'=>'present|nullable|string|max:220000',
    ]);
    if ($data['photo'] !== null) {
        $bytes = base64_decode(substr($data['photo'],23),true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        abort_unless(str_starts_with($data['photo'],'data:image/jpeg;base64,') &&
            $info && $info[2]===IMAGETYPE_JPEG && max($info[0],$info[1])<=800,422);
    }
    return DB::transaction(function () use ($id,$data) {
        $form = DB::table('forms')->lockForUpdate()->where("id",$id)->firstOrFail();
        abort_unless($form->revision == $data['revision'] &&
            in_array($data['item'],json_decode($form->items),true),409);
        $key = ['form_id'=>$id,'item_hash'=>hash('sha256',$data['item'])];
        if ($data['photo'] === null) {
            DB::table('item_photos')->where($key)->delete();
        } else {
            DB::table('item_photos')->updateOrInsert($key,['photo'=>$data['photo']]);
        }
        return ['ok'=>true];
    });
})->middleware('throttle:60,1');
