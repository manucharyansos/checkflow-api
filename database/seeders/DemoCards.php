<?php
namespace Database\Seeders;

use App\{Planner, User};
use Illuminate\Support\Facades\{DB, Hash};
use RuntimeException;

final class DemoCards
{
    // Synthetic fixtures only. Keep the private employee list out of the repository.
    private const SITES = ['Գրասենյակ', 'Արտադրամաս 1', 'Արտադրամաս 2'];
    private const TASKS = [
        [
            ['Արտաքին զննում','Ազդանշանի անջատում','Դռների բացում','Լուսավորություն','Սերվերային սենյակ','Տեսախցիկներ','Հրդեհային անվտանգություն'],
            ['Սենյակների զննում','Տեխնիկայի անջատում','Խոհանոցի ստուգում','Հոսանքի ստուգում','Պատուհանների փակում','Ներքին դռներ','Լույսերի անջատում','Տեսախցիկներ','Ազդանշան և մուտքի փակում'],
        ],
        [
            ['Դարպասների զննում','Ազդանշանի անջատում','Էլեկտրական վահանակ','Լուսավորություն','Կոմպրեսոր','Լազեր','Ծռման հաստոց','Եռակցման տեղամաս','Ներկման խցիկ'],
            ['Տեղամասերի զննում','Լազերի անջատում','Ծռման հաստոց','Եռակցման սարքեր','Ներկման խցիկ','Կոմպրեսոր','Հրդեհային անվտանգություն','Էլեկտրական վահանակ','Դարպասներ','Տեսախցիկներ','Ազդանշան և մուտքի փակում'],
        ],
    ];
    private const OWNERS = [
        [[0,0,0,2,1,1,0],[0,1,2,2,2,0,2,1,0]],
        [[0,0,1,1,1,2,3,4,5],[0,2,3,4,5,1,0,1,0,0,0]],
        [[0,0,1,1,1,2,3,4,5],[0,2,1,3,4,5,1,0,1,0,0]],
    ];

    public function prepare(string $siteSuffix = ''): void
    {
        $manual = DB::table('events')->where('action','assign')->pluck('payload')
            ->map(fn($v)=>json_decode($v,true)['form'] ?? null);
        foreach (self::SITES as $n=>$site) {
            $site .= $siteSuffix;
            $staff = $this->staff($site);
            $forms = DB::table('forms')->where('site',$site)->lockForUpdate()->get();
            $assigned = $forms->flatMap(fn($f)=>json_decode($f->owners ?? '[]',true))->filter();
            if (!$staff->count() && !$assigned->count()) {
                for ($i=1; $i<=($n===0 ? 3 : 6); $i++) {
                    $email = "demo-$n-$i@example.invalid";
                    if (User::whereEmail($email)->exists()) {
                        throw new RuntimeException("Demo account conflict: $email");
                    }
                    $staff->push(User::create([
                        'name'=>"Թեստ $i (թեստ)", 'site'=>$site, 'role'=>'worker',
                        'email'=>$email, 'password'=>Hash::make(bin2hex(random_bytes(24))),
                    ]));
                }
            }
            // Never transfer a real assignment to a fixture.
            if ($assigned->diff($staff->pluck('id'))->isNotEmpty()) {
                continue;
            }
            foreach (['Բացում','Փակում'] as $p=>$phase) {
                $form = $forms->firstWhere('phase', $phase.' (թեստ)') ?? $forms->firstWhere('phase',$phase);
                if (!$form) {
                    $id = DB::table('forms')->insertGetId([
                        'site'=>$site,'phase'=>$phase,'days'=>'1234567','deadline'=>$p?'18:00':'09:00',
                        'items'=>json_encode(self::TASKS[min(1,$n)][$p]),
                    ]);
                    $form = DB::table('forms')->find($id);
                }
                $replace = false;
                if (!$manual->contains($form->id) && !array_filter(json_decode($form->owners ?? '[]',true))) {
                    $owners = [];
                    foreach (json_decode($form->items) as $j=>$item) {
                        $index = self::OWNERS[$n][$p][$j] ?? $j;
                        $owners[] = $staff[$index % $staff->count()]->id;
                    }
                    $form->owners = json_encode($owners);
                    DB::table('forms')->where('id',$form->id)->update([
                        'owners'=>$form->owners, 'revision'=>$form->revision+1,
                    ]);
                    $replace = true;
                }
                Planner::today($form, $replace);
            }
        }
    }

    private function staff(string $site)
    {
        return User::where('site',$site)->where('role','worker')
            ->where('name','like','% (թեստ)')->orderBy('id')->lockForUpdate()->get();
    }

    public function activate(array $imported = []): array
    {
        $key = config('app.key');
        if (!$key) throw new RuntimeException('Missing APP_KEY. Run php artisan key:generate on a new installation.');
        $report = [];
        $manual = DB::table('events')->where('action','card')->pluck('payload')
            ->map(fn($v)=>json_decode($v,true)['worker'] ?? null);
        foreach (self::SITES as $site) {
            $users = $this->staff($site);
            if ($imported) {
                $users = $users->merge(User::whereIn('id',$imported)->where('role','worker')
                    ->where('site',$site)->lockForUpdate()->get());
            }
            foreach ($users as $user) {
                $where = ['site'=>$site,'worker'=>$user->id];
                $card = DB::table('kiosk_cards')->where($where)->lockForUpdate()->first();
                $label = $card->label ?? preg_replace('/ \(թեստ\)$/u','',$user->name);
                $pin = sprintf('%04d', hexdec(substr(hash_hmac('sha256','checkflow-demo:'.$user->email,$key),0,7)) % 10000);
                if (!$card && $manual->contains($user->id)) {
                    $pin = 'Disabled by admin';
                } elseif (!$card) {
                    $label = mb_substr($label,0,70);
                    DB::table('kiosk_cards')->insert($where+['label'=>$label,'pin_hash'=>Hash::make($pin)]);
                } elseif (!$card->pin_hash) {
                    DB::table('kiosk_cards')->where('id',$card->id)->update(['pin_hash'=>Hash::make($pin)]);
                } elseif (!Hash::check($pin,$card->pin_hash)) {
                    $pin = 'Custom PIN (unchanged)';
                }
                $today = DB::table('runs')->where('day',today()->toDateString())
                    ->where('site',$site)->where('assignee',$user->id)->count();
                $report[] = [$site,$label,$pin,$today];
            }
        }
        return $report;
    }
}
