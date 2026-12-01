<?php

namespace App\Support;

use App\Models\Intern;
use App\Models\Journal;
use App\Models\Task;
use Illuminate\Support\Collection;

/**
 * Activités d'un stagiaire sur la période de son stage, pour sa fiche et son rapport :
 * celles notées par le tuteur, les tâches de son compte Dash4 s'il en a un, et les journaux d'intervention
 * où il figure parmi les intervenants (par son compte, ou par son nom saisi comme intervenant).
 */
final class InternActivities
{
    /**
     * @return array{manual: Collection, tasks: Collection, journals: Collection, projects: Collection}
     */
    public static function for(Intern $intern): array
    {
        $from = $intern->start_date->copy()->startOfDay();
        $to = $intern->end_date->copy()->endOfDay();
        $manual = $intern->activities()->with('project:id,name')->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get();

        $tasks = collect();
        if ($intern->user_id) {
            $tasks = Task::query()->with('project:id,name')
                ->whereHas('assignees', fn ($q) => $q->whereKey($intern->user_id))
                ->where(fn ($q) => $q->whereBetween('starts_at', [$from, $to])->orWhereBetween('due_date', [$from->toDateString(), $to->toDateString()])
                    ->orWhereBetween('completed_at', [$from, $to]))
                ->get()
                ->sortBy(fn (Task $t) => ($t->starts_at ?? $t->due_date ?? $t->completed_at ?? $t->created_at)?->timestamp)->values();
        }

        $names = array_unique([
            mb_strtolower($intern->fullName()),
            mb_strtolower(trim($intern->lastname.' '.$intern->firstname)),
        ]);
        $journals = Journal::query()->with('project:id,name')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->whereHas('participants', function ($q) use ($intern, $names) {
                $q->where(function ($w) use ($intern, $names) {
                    if ($intern->user_id) {
                        $w->where('user_id', $intern->user_id);
                    }
                    $w->orWhereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(name))'), $names);
                });
            })
            ->orderBy('date')->orderBy('id')->get();

        $projects = collect([...$manual->pluck('project'), ...$tasks->pluck('project'), ...$journals->pluck('project')])
            ->filter()->unique('id')->sortBy('name')->values();

        return ['manual' => $manual, 'tasks' => $tasks, 'journals' => $journals, 'projects' => $projects];
    }
}
