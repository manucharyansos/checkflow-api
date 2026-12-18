<?php
use Illuminate\Support\Facades\{DB,Route};
use Illuminate\Http\Request;

function sheetKeys(int $form, array $items): array
{
    $seen = [];
    $keys = [];
    foreach ($items as $item) {
        $seen[$item] = ($seen[$item] ?? 0) + 1;
        $keys[] = 'q'.$form.'_'.hash('sha256', $item.'#'.$seen[$item]);
    }
    return $keys;
}

function sheetLayouts($monthly)
{
    $query = DB::table('sheet_layouts');
    if (!manager()) {
        $query->where('site',auth()->user()->site);
    }
    $allowed = [];
    foreach ($monthly as $row) {
        foreach (sheetKeys($row->form_id,json_decode($row->items)) as $key) {
            $allowed[$key] = true;
        }
    }
    return $query->get()->map(function ($row) use ($allowed) {
        $settings = json_decode($row->settings,true);
        if (!manager()) {
            $settings['columns'] = array_values(array_filter($settings['columns'] ?? [],
                fn($col)=>!str_starts_with($col['id'],'q') || isset($allowed[$col['id']])));
        }
        return ['site'=>$row->site,'revision'=>$row->revision,'settings'=>$settings];
    });
}

Route::post('sheet-layout', function (Request $r) {
    abort_unless($r->user()->role==='admin',403);
    $d=$r->validate([
        'site'=>'required|string|max:100|exists:forms,site',
        'revision'=>'required|integer|min:0',
        'settings'=>'present|array:text,colors,columns,metrics,height,font,chart',
        'settings.text'=>'sometimes|array|max:100',
        'settings.text.*'=>'nullable|string|max:2000',
        'settings.colors'=>'sometimes|array|max:12',
        'settings.colors.*'=>['required','regex:/^#[a-fA-F0-9]{6}$/'],
        'settings.columns'=>'sometimes|array|list|max:500',
        'settings.columns.*'=>'array:id,label,width,hidden',
        'settings.columns.*.id'=>'required|string|distinct|max:100|regex:/^[a-zA-Z0-9_]+$/',
        'settings.columns.*.label'=>'nullable|string|max:500',
        'settings.columns.*.width'=>'required|integer|min:44|max:440',
        'settings.columns.*.hidden'=>'required|boolean',
        'settings.metrics'=>'sometimes|array|list|max:20',
        'settings.metrics.*'=>'string|distinct|max:40',
        'settings.height'=>'sometimes|integer|between:26,70',
        'settings.font'=>'sometimes|integer|between:10,18',
        'settings.chart'=>'sometimes|boolean',
    ]);
    abort_if(strlen(json_encode($d['settings']))>500000,422);
    return DB::transaction(function() use ($d){
        $key=['site'=>$d['site']];
        DB::table('forms')->where($key)->orderBy('id')->lockForUpdate()->firstOrFail();
        $previous=DB::table('sheet_layouts')->where($key)->lockForUpdate()->first();
        abort_if(($previous->revision??0)!==$d['revision'],409,'Կարգավորումները փոխվել են։ Թարմացրու էջը։');
        DB::table('sheet_layouts')->updateOrInsert($key,[
            'revision'=>$d['revision']+1,'settings'=>json_encode($d['settings']),
            'created_at'=>$previous->created_at??now(),'updated_at'=>now()
        ]);
        recordEvent(null,'sheet-layout',$key+['revision'=>$d['revision']+1]);
        return ['ok'=>true];
    });
});
