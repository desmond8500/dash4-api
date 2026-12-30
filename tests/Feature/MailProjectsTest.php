<?php

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\Quote;
use App\Support\InvoiceReminders;
use App\Support\MailProjects;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->admin = userWithRole('admin');
    Sanctum::actingAs($this->admin);
    $this->client = Client::factory()->create(['name' => 'CBAO']);
    $this->site = Project::factory()->create(['client_id' => $this->client->id, 'name' => 'Siège Plateau']);
    $this->agency = Project::factory()->create(['client_id' => $this->client->id, 'name' => 'Agence Thiès']);
});

it("cite le projet dans l'objet et le texte d'un devis", function () {
    $quote = Quote::factory()->create(['client_id' => $this->client->id, 'project_id' => $this->site->id, 'title' => 'Vidéosurveillance']);
    $draft = $this->getJson("/api/v1/quotes/{$quote->id}/email-draft")->assertOk()->json('data');
    expect($draft['subject'])->toBe("Devis {$quote->number} — Projet Siège Plateau — Vidéosurveillance")
        ->and($draft['message'])->toContain("notre devis {$quote->number} pour « Vidéosurveillance », projet « Siège Plateau ».");

    // Titre identique au projet : une seule fois
    $quote->update(['title' => 'Siège Plateau']);
    $draft = $this->getJson("/api/v1/quotes/{$quote->id}/email-draft")->json('data');
    expect($draft['subject'])->toBe("Devis {$quote->number} — Projet Siège Plateau")
        ->and($draft['message'])->toContain("notre devis {$quote->number}, projet « Siège Plateau ».");

    // Sans projet : rien d'ajouté
    $quote->update(['title' => 'Alarme', 'project_id' => null]);
    expect($this->getJson("/api/v1/quotes/{$quote->id}/email-draft")->json('data.subject'))->toBe("Devis {$quote->number} — Alarme");
});

it("cite tous les projets d'un devis groupé", function () {
    $group = Quote::factory()->create(['client_id' => $this->client->id, 'project_id' => null, 'title' => 'Ensemble']);
    foreach ([$this->site, $this->agency, $this->site] as $project) {
        Quote::factory()->create(['client_id' => $this->client->id, 'project_id' => $project->id, 'issued_at' => '2026-12-01'])->forceFill(['group_quote_id' => $group->id])->save();
    }
    $draft = $this->getJson("/api/v1/quotes/{$group->id}/email-draft")->assertOk()->json('data');
    expect($draft['subject'])->toBe("Devis {$group->number} — Projets Siège Plateau et Agence Thiès — Ensemble")
        ->and($draft['message'])->toContain('projets « Siège Plateau » et « Agence Thiès »');
});

it('cite le projet dans une facture et ses relances', function () {
    $invoice = Invoice::factory()->create(['client_id' => $this->client->id, 'project_id' => $this->site->id, 'title' => 'Acompte']);
    $invoice->forceFill(['status' => 'issued', 'number' => 'FAC-2026-0901', 'issued_at' => '2026-11-01', 'due_at' => '2026-11-15'])->save();
    $draft = $this->getJson("/api/v1/invoices/{$invoice->id}/email-draft")->assertOk()->json('data');
    expect($draft['subject'])->toBe('Facture FAC-2026-0901 — Projet Siège Plateau — Acompte')
        ->and($draft['message'])->toContain('facture FAC-2026-0901 (Acompte), projet « Siège Plateau ».');

    $reminder = InvoiceReminders::draft($invoice->fresh(), $this->admin);
    expect($reminder['subject'])->toBe('Rappel — facture FAC-2026-0901 — Projet Siège Plateau')
        ->and($reminder['message'])->toContain('(Acompte), projet « Siège Plateau », arrivée à échéance');
});

it("raccourcit la liste des projets dans l'objet, pas dans le texte", function () {
    $projects = MailProjects::named('A', 'B', null, 'C', 'D', 'E', 'A');
    expect($projects->subject('Relevé REL-1'))->toBe('Relevé REL-1 — Projets A, B, C et 2 autres')
        ->and($projects->text())->toBe(', projets « A », « B », « C », « D » et « E »')
        ->and(MailProjects::named(null, ' ')->text())->toBe('');
});
