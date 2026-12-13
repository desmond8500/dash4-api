<?php

namespace App\Support\BrandHub\Mcp;

use RuntimeException;

/** Erreur de protocole JSON-RPC (méthode inconnue, outil inconnu, paramètres invalides) : code JSON-RPC puis message. */
class McpError extends RuntimeException
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
