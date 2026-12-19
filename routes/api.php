<?php
use Illuminate\Support\Facades\{Route, DB, Hash};
use Illuminate\Http\Request;
use App\User;
function manager()
{
    return in_array(auth()->user()->role, ["admin", "reviewer"]);
}
function scopeRuns()
{
    $q = DB::table("runs");
    if (!manager()) {
        if (\App\Kiosk::active() || !sectionLead()) {
            $q->where("assignee", auth()->id());
        }
        $q->where("site", auth()->user()->site);
    }
    return $q;
}
function recordEvent($id, $action, $data)
{
    DB::table("events")->insert([
        "user_id" => auth()->id(),
        "run_id" => $id,
        "action" => $action,
        "payload" => json_encode($data),
        "at" => now(),
    ]);
}
Route::post("login", function (Request $r) {
    $r->validate([
        "email" => "required|email",
        "password" => "required|string",
    ]);
    $u = User::whereEmail($r->email)->first();
    abort_unless(
        $u && Hash::check($r->password, $u->password),
        401,
        "Մուտքի տվյալները սխալ են",
    );
    return [
        "token" => $u->createToken("client", ["*"], now()->addHours(12))
            ->plainTextToken,
    ];
})->middleware("throttle:10,1");
require __DIR__ . "/kiosk.php";
Route::middleware(["auth:sanctum", \App\Kiosk::class])->group(function () {
    require __DIR__ . "/people.php";
    require __DIR__ . "/photos.php";
    require __DIR__ . "/layouts.php";
    Route::post("logout", function (Request $r) {
        $r->user()->currentAccessToken()->delete();
        return ["ok" => true];
    });
    Route::get("state", function (Request $r) {
        $r->validate(["day" => "nullable|date_format:Y-m-d"]);
        $day = $r->day ?? today()->toDateString();
        // Local installations may have no scheduler. Only plan today, never backfill history.
        if ($day === today()->toDateString()) {
            $missing = DB::table("forms")
                ->where("days", "like", "%" . now()->format("N") . "%")
                ->when(!manager(), fn($q) => $q->where("site", $r->user()->site))
                ->whereNotExists(fn($q) => $q->selectRaw("1")->from("runs")
                    ->whereColumn("runs.form_id", "forms.id")->where("day", $day))
                ->pluck("id");
            foreach ($missing as $id) {
                DB::transaction(function () use ($id) {
                    $form = DB::table("forms")->lockForUpdate()->find($id);
                    if ($form) {
                        \App\Planner::today($form);
                    }
                }, 3);
            }
        }
        $runs = scopeRuns()->where("day", $day)->get();
        $criticalByForm = \Illuminate\Support\Facades\Schema::hasColumn("forms", "critical")
            ? DB::table("forms")->whereIn("id", $runs->pluck("form_id")->unique())->pluck("critical", "id")
            : collect();
        foreach ($runs as $a) {
            $a->critical = array_values(array_intersect(
                json_decode($criticalByForm[$a->form_id] ?? "[]", true) ?: [],
                json_decode($a->items, true) ?: [],
            ));
            $a->items = json_decode($a->items);
            $a->answers = json_decode($a->answers);
            $a->late = ($a->submitted ?? now()->toDateTimeString()) > $a->due;
        }
        if (\App\Kiosk::active()) {
            foreach ($runs as $run) {
                $run->photos = inspectionPhotos($run->form_id, $run->items);
            }
            return response()->json(["day"=>$day,"runs"=>$runs])->header("Cache-Control","no-store");
        }
        // Context for the issues page: area, phase, day and who reported it.
        $issues = DB::table("issues")
            ->leftJoin("runs", "runs.id", "=", "issues.run_id")
            ->leftJoin("forms", "forms.id", "=", "runs.form_id")
            ->whereIn("issues.run_id", scopeRuns()->select("id"))
            ->select(
                "issues.*",
                "runs.site as site",
                "runs.phase as phase",
                "runs.day as day",
                DB::raw("COALESCE(runs.author, runs.assignee) as reporter"),
                \Illuminate\Support\Facades\Schema::hasColumn("forms", "critical")
                    ? "forms.critical as form_critical"
                    : DB::raw("NULL as form_critical"),
            )
            ->orderByDesc("issues.id")
            ->get()
            ->map(function ($i) {
                $i->critical = in_array($i->question, json_decode($i->form_critical ?? "[]", true) ?: [], true);
                unset($i->form_critical);
                return $i;
            });
        $forms = manager()
            ? DB::table("forms")
                ->get()
                ->map(function ($f) {
                    $f->items = json_decode($f->items);
                    $f->keys = sheetKeys($f->id, $f->items);
                    $f->owners = json_decode($f->owners ?? "[]");
                    $f->critical = json_decode($f->critical ?? "[]") ?: [];
                    return $f;
                })
            : [];
        $monthly = scopeRuns()
            ->where("day", "like", substr($day, 0, 7) . "%")
            ->orderBy("day")
            ->orderBy("id")
            ->get();
        return [
            "today" => today()->toDateString(),
            "lead" => sectionLead(),
            // Non-managers see only their own area's lead.
            "leads" => manager()
                ? DB::table("section_leads")->get()
                : DB::table("section_leads")->where("site", $r->user()->site)->get(),
            // Security chief(s): name and email for the summary's supervisor / emergency contact.
            "reviewers" => DB::table("users")->where("role", "reviewer")->get(["id", "name", "email"]),
            "layouts" => sheetLayouts($monthly),
            "grid" => $monthly->map(
                fn($row) => array_replace((array) $row, [
                    "items" => json_decode($row->items),
                    "keys" => sheetKeys($row->form_id, json_decode($row->items)),
                    "answers" => json_decode($row->answers),
                ]),
            ),
            "me" => $r->user(),
            "month" => $monthly
                ->groupBy(fn($a) => $a->form_id)
                ->map(function ($group) {
                    $sent = $group->whereIn("status", [
                        "submitted",
                        "approved",
                    ]);
                    $count = $group->count();
                    $replies = $sent->flatMap(
                        fn($a) => json_decode($a->answers, true),
                    );
                    return [
                        "site" => $group->first()->site,
                        "phase" => $group->first()->phase,
                        "planned" => $count,
                        "sent" => $sent->count(),
                        "approved" => $group
                            ->where("status", "approved")
                            ->count(),
                        "na" => $replies->where("value", "na")->count(),
                        "no" => $replies->where("value", "no")->count(),
                        "percent" => round(($sent->count() * 100) / $count, 1),
                    ];
                })
                ->values(),
            "day" => $day,
            "runs" => $runs,
            "issues" => $issues,
            "forms" => $forms,
            "users" => teamMembers(),
            "events" => manager()
                ? DB::table("events")->latest("id")->limit(100)->get()
                : [],
        ];
    });
    Route::post("users", function (Request $r) {
        abort_unless($r->user()->role === "admin", 403);
        $d = $r->validate([
            "name" => "required|string|max:100",
            "role" => "required|in:worker,reviewer",
            "site" => "required_if:role,worker|nullable|exists:forms,site",
            "email" => "required|email|unique:users|max:180",
            "password" => "required|string|min:8|max:72",
        ]);
        abort_if(
            strlen($d["password"]) > 72,
            422,
            "Գաղտնաբառը պետք է լինի առավելագույնը 72 բայթ։",
        );
        if ($d["role"] === "reviewer") {
            $d["site"] = null;
        }
        $d["password"] = Hash::make($d["password"]);
        return User::create($d);
    });
    Route::post("forms/{id}/owners", function (Request $r, int $id) {
        abort_unless($r->user()->role === "admin", 403);
        return DB::transaction(function () use ($id, $r) {
            $f = DB::table("forms")->lockForUpdate()->find($id);
            abort_unless($f, 404);
            $d = $r->validate([
                "revision" => "required|integer",
                "owners" => [
                    "required",
                    "array",
                    "list",
                    "size:" . count(json_decode($f->items)),
                ],
                "owners.*" => [
                    "nullable",
                    "integer",
                    Illuminate\Validation\Rule::exists("users", "id")
                        ->where("role", "worker")
                        ->where("site", $f->site),
                ],
            ]);
            abort_if(
                $f->revision != $d["revision"],
                409,
                "Թարմացրու ստուգաթերթը։",
            );
            $f->owners = json_encode(
                array_map(
                    fn($v) => $v === null ? null : (int) $v,
                    $d["owners"],
                ),
            );
            DB::table("forms")
                ->where("id", $id)
                ->update([
                    "owners" => $f->owners,
                    "revision" => $f->revision + 1,
                ]);
            $applied = \App\Planner::today($f, true);
            recordEvent(null, "assign", [
                "form" => $id,
                "owners" => $d["owners"],
                "today" => $applied,
            ]);
            return ["ok" => true, "today" => $applied];
        });
    });
    Route::post("forms", function (Request $r) {
        abort_unless($r->user()->role === "admin", 403);
        $d = $r->validate([
            "site" => "required|string|max:100",
            "phase" => "required|string|max:50",
            "items" => "required|array|min:1|max:100",
            "items.*" => "required|string|max:500",
            "deadline" => "required|date_format:H:i",
            "days" => 'required|regex:/^[1-7]{1,7}$/',
            "critical" => "nullable|array|max:100",
            "critical.*" => "string|max:500",
        ]);
        if (!\Illuminate\Support\Facades\Schema::hasColumn("forms", "critical")) {
            unset($d["critical"]);
        } elseif (array_key_exists("critical", $d)) {
            $d["critical"] = json_encode(array_values(array_intersect($d["critical"] ?? [], $d["items"])));
        }
        DB::transaction(function () use ($d) {
            $key = ["site" => $d["site"], "phase" => $d["phase"]];
            $old = DB::table("forms")->where($key)->lockForUpdate()->first();
            if ($old) {
                $items = json_decode($old->items);
                $owners = json_decode($old->owners ?? "[]");
                // Only carry over unambiguous exact matches after a template edit.
                $d["owners"] = json_encode(
                    array_map(function ($item) use ($items, $owners, $d) {
                        $matches = array_keys($items, $item, true);
                        return count($matches) === 1 &&
                            count(array_keys($d["items"], $item, true)) === 1
                            ? $owners[$matches[0]] ?? null
                            : null;
                    }, $d["items"]),
                );
                $d["revision"] = $old->revision + 1;
            }
            $d["items"] = json_encode(array_values($d["items"]));
            DB::table("forms")->updateOrInsert($key, $d);
            recordEvent(null, "form", $d);
        });
        Illuminate\Support\Facades\Artisan::call("flow:day");
        return ["ok" => true];
    });
    Route::post("runs/{id}", function (Request $r, int $id) {
        return DB::transaction(function () use ($r, $id) {
            $a = scopeRuns()->where("id", $id)->lockForUpdate()->firstOrFail();
            abort_if(\App\Kiosk::active() && $a->day !== today()->toDateString(),403);
            $r->validate([
                "version" => "required|integer",
                "action" => "required|in:save,submit,approve,return",
            ]);
            abort_if(
                $a->version != $r->version,
                409,
                "Տվյալները փոխվել են։ Թարմացրու էջը։",
            );
            $v = ["version" => $a->version + 1];
            if (in_array($r->action, ["save", "submit"])) {
                abort_unless(
                    auth()->user()->role === "worker" &&
                        $a->assignee === auth()->id() &&
                        in_array($a->status, [
                            "pending",
                            "draft",
                            "returned",
                        ]) &&
                        (!$a->author || $a->author === auth()->id()),
                    403,
                );
                $items = json_decode($a->items);
                $submit = $r->action === "submit";
                $r->validate([
                    "answers" => [
                        "required",
                        "array",
                        "list",
                        "size:" . count($items),
                    ],
                    "answers.*.value" => [
                        $submit ? "required" : "nullable",
                        "in:yes,no,na",
                    ],
                    "answers.*.note" => "nullable|string|max:1500",
                    "answers.*" => "array:value,note",
                ]);
                foreach ($r->answers as $i => $answer) {
                    if ($submit && $answer["value"] === "na") {
                        abort_if(
                            trim($answer["note"] ?? "") === "",
                            422,
                            "Հիմնավորիր՝ ինչու չի կիրառվում",
                        );
                    }
                    if ($submit && ($answer["value"] ?? "") === "no") {
                        $note = trim($answer["note"] ?? "");
                        abort_if($note === "", 422, "Նշիր խնդրի պատճառը");
                        \App\Issue::firstOrCreate(
                            [
                                "run_id" => $id,
                                "question" => $items[$i],
                                "note" => $note,
                            ],
                            ["created_at" => now(), "updated_at" => now()],
                        );
                    }
                }
                $v += [
                    "status" => $submit ? "submitted" : "draft",
                    "author" => auth()->id(),
                    "answers" => json_encode($r->answers),
                    "submitted" => $submit ? now() : null,
                ];
            } else {
                abort_unless(
                    manager() &&
                        $a->status === "submitted" &&
                        $a->author !== auth()->id(),
                    403,
                );
                $r->validate([
                    "feedback" =>
                        "required_if:action,return|nullable|string|max:1000",
                ]);
                $v += [
                    "status" =>
                        $r->action === "approve" ? "approved" : "returned",
                    "feedback" => $r->feedback,
                ];
            }
            DB::table("runs")->where("id", $id)->update($v);
            recordEvent($id, $r->action, $v);
            return ["ok" => true];
        });
    });
    Route::post("issues/{id}", function (Request $r, int $id) {
        abort_unless(manager(), 403);
        $a = DB::table("issues")->find($id);
        abort_unless($a, 404);
        $d = $r->validate([
            "owner" => "required|string|max:100",
            "status" => "required|in:open,working,closed",
            "resolution" =>
                "required_if:status,closed|nullable|string|max:1500",
        ]);
        DB::table("issues")
            ->where("id", $id)
            ->update($d + ["updated_at" => now()]);
        recordEvent($a->run_id, "issue", ["id" => $id] + $d);
        return ["ok" => true];
    });
});
