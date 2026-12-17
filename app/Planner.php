<?php
namespace App;
use Illuminate\Support\Facades\DB;

final class Planner
{
    // Caller holds the template lock. Never rewrite records with answers.
    public static function today(object $form, bool $replace = false): bool
    {
        $date = now();
        $day = $date->toDateString();
        $query = DB::table("runs")
            ->where("day", $day)
            ->where("form_id", $form->id);
        $existing = $query->lockForUpdate()->get();
        if ($existing->isNotEmpty()) {
            if (
                !$replace ||
                $existing->contains(
                    fn($r) => $r->status !== "pending" || $r->author !== null,
                )
            ) {
                return false;
            }
            $query->delete();
        }
        if (!str_contains($form->days, $date->format("N"))) {
            return false;
        }
        $owners = json_decode($form->owners ?? "[]", true);
        $groups = [];
        foreach (json_decode($form->items) as $i => $item) {
            $groups[$owners[$i] ?? 0][] = $item;
        }
        foreach ($groups as $user => $questions) {
            DB::table("runs")->insert([
                "assignee" => $user,
                "form_id" => $form->id,
                "site" => $form->site,
                "phase" => $form->phase,
                "items" => json_encode($questions),
                "day" => $day,
                "due" => $day . " " . $form->deadline,
            ]);
        }
        return true;
    }
}
