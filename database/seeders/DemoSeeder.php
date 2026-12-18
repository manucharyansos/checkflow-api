<?php

namespace Database\Seeders;

use App\Planner;
use App\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Hash, Schema, Validator};
use RuntimeException;

final class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $db = DB::connection();
        if (!app()->environment('local') || $db->getDriverName() !== 'mysql'
            || $db->getDatabaseName() !== 'checkflow'
            || !in_array($db->getConfig('host'), ['localhost','127.0.0.1','::1'], true)
            || $db->getConfig('write') || $db->getConfig('read')) {
            throw new RuntimeException('DemoSeeder requires local MySQL database checkflow.');
        }
        if (!Schema::hasColumn('runs', 'assignee') || !Schema::hasTable('kiosk_cards')) {
            throw new RuntimeException('Run php artisan migrate first.');
        }
        $path = env('CHECKFLOW_DEMO_FILE', storage_path('app/private/CheckFlow-Demo.json'));
        $cards = new DemoCards();
        if (!$path || !is_file($path)) {
            $this->command?->info('Using local test accounts and built-in defaults. No private file loaded.');
            $rows = DB::transaction(function () use ($cards) {
                $cards->prepare();
                return $cards->activate();
            });
            $this->command?->table(['Site','Card','PIN','Runs today'], $rows);
            return;
        }
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        Validator::make($data, [
            'password'=>'required|string|min:8|max:72',
            'users'=>'required|array|list',
            'users.*.name'=>'required|string|max:100',
            'users.*.email'=>'required|email|distinct:ignore_case|max:180',
            'users.*.role'=>'required|in:worker,reviewer',
            'users.*.site'=>'present|nullable|string|max:100',
            'forms'=>'required|array|list',
            'forms.*.site'=>'required|string|max:100',
            'forms.*.phase'=>'required|string|max:40',
            'forms.*.deadline'=>'required|date_format:H:i',
            'forms.*.items'=>'required|array|list|max:100',
            'forms.*.items.*'=>'required|string|max:500',
            'forms.*.owners'=>'required|array|list',
            'forms.*.owners.*'=>'required|integer|min:0',
        ])->validate();
        if (strlen($data['password']) > 72) {
            throw new RuntimeException('Password exceeds 72 bytes.');
        }
        [$report,$rows] = DB::transaction(function () use ($data,$cards) {
            $ids = $this->employees($data['users'], $data['password']);
            $report = [];
            foreach ($data['forms'] as $row) {
                $key = $row['site'].' / '.$row['phase'];
                if (isset($report[$key]) || count($row['owners']) !== count($row['items'])) {
                    throw new RuntimeException("Invalid template: $key");
                }
                $owners = [];
                foreach ($row['owners'] as $index) {
                    $user = $data['users'][$index] ?? null;
                    if (!$user || $user['role'] !== 'worker' || $user['site'] !== $row['site']) {
                        throw new RuntimeException("Invalid site or owner: $key");
                    }
                    $owners[] = $ids[$index];
                }
                $report[$key] = $this->plan($row, $owners);
            }
            return [$report,$cards->activate($ids)];
        });
        $this->command?->table(['Site','Card','PIN','Runs today'], $rows);
        foreach ($report as $key => $line) {
            $this->command?->info("$key $line");
        }
        $this->command?->info(sprintf('OK: %d accounts, %d templates, %d items.',
            count($data['users']), count($report), array_sum(array_map('count',array_column($data['forms'],'items')))));
    }

    private function employees(array $users, string $password): array
    {
        $ids = [];
        foreach ($users as $row) {
            $user = User::where('email', $row['email'])->lockForUpdate()->first();
            if (!$user) {
                $user = User::create([
                    'name'=>$row['name'], 'email'=>$row['email'], 'role'=>$row['role'],
                    'site'=>$row['site'], 'password'=>Hash::make($password),
                ]);
            } elseif ($user->name !== $row['name'] || $user->site !== $row['site']
                || $user->role !== $row['role'] || !Hash::check($password, $user->password)) {
                throw new RuntimeException('Existing account conflict: '.$row['email'].'. Rolled back.');
            }
            $ids[] = $user->id;
        }
        return $ids;
    }

    private function plan(array $row, array $owners): string
    {
        $expected = [];
        foreach ($owners as $i=>$id) {
            $expected[$id][] = $row['items'][$i];
        }
        $base = ['site'=>$row['site'], 'phase'=>$row['phase']];
        $copy = ['site'=>$row['site'], 'phase'=>$row['phase'].' (թեստ)'];
        $read = fn($key)=>DB::table('forms')->where($key)->lockForUpdate()->first();
        $form = $read($copy) ?? $read($base);
        $target = $base;
        if ($form) {
            $existing = json_decode($form->owners ?? '[]', true);
            $runs = $this->runs($form->id);
            $started = $runs->contains(fn($r)=>$r->status !== 'pending' || $r->author !== null || $r->answers !== null);
            $conflict = json_decode($form->items,true) !== $row['items']
                || (array_filter($existing) && $existing !== $owners)
                || !str_contains($form->days, now()->format('N'))
                || ($started && !$this->matches($runs, $expected));
            if ($conflict) {
                if ($form->phase === $copy['phase']) {
                    throw new RuntimeException('Existing test template conflict: '.$form->id);
                }
                $target = $copy;
                $form = null;
            }
        }
        if (!$form) {
            DB::table('forms')->insert($target + [
                'items'=>json_encode($row['items']), 'owners'=>json_encode($owners),
                'days'=>'1234567', 'deadline'=>$row['deadline'],
            ]);
            $form = $read($target);
        } elseif ($existing !== $owners) {
            $form->owners = json_encode($owners);
            DB::table('forms')->where('id',$form->id)->update([
                'owners'=>$form->owners, 'revision'=>$form->revision+1,
            ]);
        }
        if (!$this->matches($this->runs($form->id), $expected)) {
            Planner::today($form, true);
        }
        if (!$this->matches($this->runs($form->id), $expected)) {
            throw new RuntimeException('Unable to schedule template '.$form->id);
        }
        return sprintf('#%d%s: %d items, %d workers', $form->id,
            $form->phase === $copy['phase'] ? ' (test copy)' : '', count($owners), count($expected));
    }

    private function runs(int $id)
    {
        return DB::table('runs')->where('form_id',$id)->where('day',today()->toDateString())
            ->lockForUpdate()->get();
    }

    private function matches($runs, array $expected): bool
    {
        $actual = [];
        foreach ($runs as $run) {
            $actual[$run->assignee] = json_decode($run->items,true);
        }
        ksort($actual);
        ksort($expected);
        return $actual === $expected;
    }
}
