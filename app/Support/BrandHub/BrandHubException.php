<?php

namespace App\Support\BrandHub;

use RuntimeException;

/**
 * Erreur du Brand Hub au format du contrat : {"error":{"code","message","details"}}.
 * Pas de dépendance au framework : la classe est aussi utilisée par les contrôles « purs » (fichiers, archives, plan).
 */
class BrandHubException extends RuntimeException
{
    /** @param list<array<string, mixed>|string> $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** @return array{code: string, message: string, details: list<mixed>} */
    public function toError(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage(), 'details' => $this->details];
    }

    /** Refus attendus (4xx) : pas d'entrée dans le journal d'erreurs ; les échecs GitHub sont journalisés par le Publisher. */
    public function report(): void {}

    public function render(): \Illuminate\Http\JsonResponse
    {
        $response = response()->json(['error' => $this->toError()], $this->status);

        return $this->retryAfter ? $response->header('Retry-After', (string) $this->retryAfter) : $response;
    }

    public static function malformed(string $message, array $details = []): self
    {
        return new self(400, 'MALFORMED_REQUEST', $message, $details);
    }

    public static function invalid(string $code, string $message, array $details = []): self
    {
        return new self(422, $code, $message, $details);
    }

    public static function tooLarge(string $message, array $details = []): self
    {
        return new self(413, 'PAYLOAD_TOO_LARGE', $message, $details);
    }

    public static function unsupported(string $code, string $message, array $details = []): self
    {
        return new self(415, $code, $message, $details);
    }

    public static function conflict(string $code, string $message, array $details = []): self
    {
        return new self(409, $code, $message, $details);
    }
}
