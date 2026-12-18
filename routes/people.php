<?php
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Hash, Route};
use Illuminate\Validation\Rule;

function sectionLead(): bool
{
    $user = auth()->user();
    return $user->role === "worker" &&
        $user->site &&
        DB::table("section_leads")
            ->where("site", $user->site)
            ->where("user_id", $user->id)
            ->exists();
}
function teamMembers()
{
    if (manager()) {
        return User::all();
    }
    if (!sectionLead()) {
        return [];
    }
    return User::where("role", "worker")
        ->where("site", auth()->user()->site)
        ->get(["id", "name", "email", "role", "site"]);
}
Route::post("section-leads", function (Request $r) {
    abort_unless($r->user()->role === "admin", 403);
    $d = $r->validate([
        "site" => "required|string|exists:forms,site",
        "user_id" => "present|nullable|integer",
    ]);
    return DB::transaction(function () use ($d) {
        $key = ["site" => $d["site"]];
        if ($d["user_id"]) {
            $u = User::whereKey($d["user_id"])
                ->where("role", "worker")
                ->where("site", $d["site"])
                ->lockForUpdate()
                ->first();
            abort_unless($u, 422, "Ընտրիր տվյալ տարածքի աշխատակցին։");
            DB::table("section_leads")->updateOrInsert($key, [
                "user_id" => $u->id,
            ]);
        } else {
            abort_if($d["user_id"] !== null, 422);
            DB::table("section_leads")->where($key)->delete();
        }
        recordEvent(null, "section-lead", $d);
        return ["ok" => true];
    });
});
Route::post("users/{id}", function (Request $r, int $id) {
    $self = $r->user()->id === $id;
    abort_unless($self || $r->user()->role === "admin", 403);
    return DB::transaction(function () use ($id, $r, $self) {
        $u = User::lockForUpdate()->findOrFail($id);
        abort_if(!$self && $u->role === "admin", 403);
        $rules = [
            "name" => "required|string|max:100",
            "email" => [
                "required",
                "email",
                "max:180",
                Rule::unique("users")->ignore($u),
            ],
            "password" => "nullable|string|min:8|max:72",
            "role" => "prohibited",
            "site" => "prohibited",
        ];
        if (!$self) {
            $rules["role"] = "required|in:worker,reviewer";
            $rules["site"] =
                "required_if:role,worker|nullable|exists:forms,site";
        }
        $d = $r->validate($rules);
        if ($self) {
            unset($d["role"], $d["site"]);
            if ($d["email"] !== $u->email || isset($d["password"])) {
                abort_unless(
                    is_string($r->current_password) &&
                        Hash::check($r->current_password, $u->password),
                    422,
                    "Մուտքագրիր գործող գաղտնաբառը։",
                );
            }
        } else {
            $d["site"] = $d["role"] === "worker" ? $d["site"] : null;
            if (
                $u->role === "worker" &&
                ($d["role"] !== $u->role || $u->site !== $d["site"])
            ) {
                $assigned = DB::table("forms")
                    ->where("site", $u->site)
                    ->lockForUpdate()
                    ->get()
                    ->contains(
                        fn($f) => in_array(
                            $id,
                            json_decode($f->owners ?? "[]", true),
                        ),
                    );
                $active = DB::table("runs")
                    ->where("assignee", $id)
                    ->whereIn("status", ["draft", "returned", "submitted"])
                    ->exists();
                $pending = DB::table("runs")
                    ->where("assignee", $id)
                    ->where("day", ">=", today()->toDateString())
                    ->where("status", "pending")
                    ->exists();
                abort_if(
                    $assigned ||
                        $active ||
                        $pending ||
                        DB::table("section_leads")
                            ->where("user_id", $id)
                            ->exists(),
                    409,
                    "Նախ փոխանցիր ղեկավարի դերն ու կցումները և ավարտիր ընթացիկ ստուգումները։",
                );
            }
        }
        if (isset($d["password"])) {
            abort_if(
                strlen($d["password"]) > 72,
                422,
                "Գաղտնաբառը գերազանցում է 72 բայթը։",
            );
            $d["password"] = Hash::make($d["password"]);
        } else {
            unset($d["password"]);
        }
        $u->fill($d);
        $fields = array_keys($u->getDirty());
        $u->save();
        if (array_intersect($fields, ["role","site"])) {
            DB::table("kiosk_cards")->where("worker",$id)->delete();
        }
        if (array_intersect($fields, ["password", "email", "role", "site"])) {
            $tokens = $u->tokens();
            if ($self) {
                $tokens->where(
                    "id",
                    "!=",
                    $r->user()->currentAccessToken()->id,
                );
            }
            $tokens->delete();
        }
        recordEvent(null, "profile", ["id" => $id, "fields" => $fields]);
        return ["ok" => true];
    });
})->middleware("throttle:12,1");
