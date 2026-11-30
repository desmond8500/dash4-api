<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Badges (cahier des charges du 30/11) : les personnes deviennent une liste à part (`badge_holders`),
 * un badge = un modèle affecté à une personne (projet et client facultatifs) avec son numéro et son état,
 * l'historique des états (`badge_events`), et les modèles gagnent une mise en page libre recto / verso.
 * Les badges existants retrouvent leur personne (créée au besoin) : rien n'est perdu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('badge_holders', function (Blueprint $table) {
            $table->id();
            $table->string('firstname')->nullable();
            $table->string('lastname');
            $table->string('photo_path')->nullable();
            $table->string('job_title')->nullable();
            $table->string('department')->nullable();
            $table->string('division')->nullable();
            // Société : un client de Dash4, ou un nom libre (sous-traitant)
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('company_name')->nullable();
            $table->string('employee_number', 100)->nullable()->index();
            $table->string('phone', 50)->nullable();
            $table->string('email')->nullable();
            $table->string('blood_group', 10)->nullable();
            $table->string('emergency_contact')->nullable();
            // Champs libres « Autre 1 » et « Autre 2 »
            $table->string('extra_1')->nullable();
            $table->string('extra_2')->nullable();
            $table->string('status', 20)->default('active'); // active, left
            $table->date('left_at')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('client_uuid')->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
            $table->index(['lastname', 'firstname']);
        });

        Schema::table('badge_templates', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('client_id')->constrained()->nullOnDelete();
            $table->text('description')->nullable()->after('name');
            $table->boolean('has_back')->default(false)->after('orientation');
            // Éléments placés librement (texte, champ, photo, logo, forme), en mm ; null = mise en page par défaut
            $table->json('front_layout')->nullable();
            $table->json('back_layout')->nullable();
            $table->string('back_background_path')->nullable();
            $table->string('number_format', 60)->default('{####}');
            $table->unsignedInteger('next_number')->default(1);
            $table->unsignedSmallInteger('default_validity_months')->nullable();
        });

        Schema::table('badges', function (Blueprint $table) {
            $table->foreignId('badge_holder_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
            $table->string('number', 60)->nullable()->after('badge_template_id');
            // to_print, printed, given, returned, expired, lost
            $table->string('status', 20)->default('to_print')->after('number');
            $table->timestamp('given_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['badge_template_id', 'status']);
        });
        Schema::table('badges', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->change();
        });

        Schema::create('badge_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('badge_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['badge_id', 'created_at']);
        });

        $this->moveExistingBadges();
    }

    /** Chaque badge existant retrouve sa personne : même matricule chez le même client, sinon même nom. */
    private function moveExistingBadges(): void
    {
        $holders = [];
        DB::table('badges')->leftJoin('projects', 'projects.id', '=', 'badges.project_id')
            ->select('badges.*', 'projects.client_id as project_client_id')
            ->orderBy('badges.id')
            ->chunk(500, function ($rows) use (&$holders) {
                foreach ($rows as $b) {
                    $client = $b->project_client_id;
                    $name = mb_strtolower(trim(($b->firstname ?? '').' '.($b->lastname ?? '')));
                    $key = $b->employee_number ? "m:{$client}:".mb_strtolower($b->employee_number) : "n:{$client}:{$name}";
                    if (! isset($holders[$key])) {
                        $holders[$key] = DB::table('badge_holders')->insertGetId([
                            'firstname' => $b->firstname,
                            'lastname' => $b->lastname ?: ($b->firstname ?: 'Sans nom'),
                            'photo_path' => $b->photo_path,
                            'job_title' => $b->job_title,
                            'department' => $b->department,
                            'division' => $b->division,
                            'client_id' => $client,
                            'employee_number' => $b->employee_number,
                            'notes' => $b->address,
                            'status' => 'active',
                            'created_at' => $b->created_at,
                            'updated_at' => now(),
                        ]);
                    }
                    DB::table('badges')->where('id', $b->id)->update([
                        'badge_holder_id' => $holders[$key],
                        'client_id' => $client,
                        'status' => $b->printed_at ? 'printed' : 'to_print',
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('badge_events');
        Schema::table('badges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('badge_holder_id');
            $table->dropConstrainedForeignId('client_id');
            $table->dropConstrainedForeignId('created_by');
            $table->dropIndex(['badge_template_id', 'status']);
            $table->dropColumn(['number', 'status', 'given_at', 'returned_at']);
        });
        Schema::table('badge_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn(['description', 'has_back', 'front_layout', 'back_layout', 'back_background_path', 'number_format', 'next_number', 'default_validity_months']);
        });
        Schema::dropIfExists('badge_holders');
    }
};
