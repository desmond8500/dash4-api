<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/** Stagiaire : fiche sans compte (ou liée à un compte Dash4), période du stage, activités. */
class Intern extends Model
{
    use SoftDeletes;

    public const STATUSES = ['upcoming' => 'À venir', 'current' => 'En cours', 'done' => 'Terminé'];

    protected $fillable = [
        'firstname', 'lastname', 'year', 'start_date', 'end_date', 'user_id', 'notes',
        'school', 'department', 'topic', 'company_tutor', 'academic_supervisor', 'evaluation',
    ];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'year' => 'integer', 'evaluation' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(InternActivity::class)->orderBy('date')->orderBy('id');
    }

    public function fullName(): string
    {
        return trim($this->firstname.' '.$this->lastname);
    }

    public function status(?Carbon $today = null): string
    {
        $today ??= today();

        return $today->lt($this->start_date) ? 'upcoming' : ($today->gt($this->end_date) ? 'done' : 'current');
    }

    /** Durée du stage, bornes comprises : « 3 mois », « 2 mois et 10 jours », « 45 jours », « 1 jour ». */
    public static function durationLabel(Carbon $start, Carbon $end): string
    {
        $from = $start->copy()->startOfDay();
        $to = $end->copy()->startOfDay()->addDay();
        $months = (int) $from->diffInMonths($to);
        $days = (int) $from->copy()->addMonthsNoOverflow($months)->diffInDays($to);
        $d = fn (int $n) => $n.' jour'.($n > 1 ? 's' : '');
        if ($months === 0) {
            return $d($days);
        }

        return $months.' mois'.($days ? ' et '.$d($days) : '');
    }

    public function duration(): string
    {
        return self::durationLabel($this->start_date, $this->end_date);
    }
}
