<?php

use App\Models\Article;
use Laravel\Sanctum\Sanctum;

it('enregistre une marge autour de la photo, de 0 à 30 %', function () {
    Sanctum::actingAs(userWithRole('storekeeper'));
    $article = Article::factory()->create();

    $this->getJson("/api/v1/articles/{$article->id}")->assertJsonPath('data.image_padding', 0);
    $this->putJson("/api/v1/articles/{$article->id}", ['image_padding' => 12])->assertOk()->assertJsonPath('data.image_padding', 12);
    $this->putJson("/api/v1/articles/{$article->id}", ['image_padding' => 31])->assertStatus(422)->assertJsonValidationErrors('image_padding');
    $this->putJson("/api/v1/articles/{$article->id}", ['image_padding' => -1])->assertStatus(422);

    expect($article->fresh()->image_padding)->toBe(12);
});

it('refuse la marge de la photo à qui ne peut pas modifier l’article', function () {
    $article = Article::factory()->create();
    Sanctum::actingAs(userWithRole('technician'));

    $this->putJson("/api/v1/articles/{$article->id}", ['image_padding' => 10])->assertForbidden();
    expect($article->fresh()->image_padding)->toBe(0);
});
