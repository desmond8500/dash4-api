<?php

namespace App\Support\BrandHub\Mcp;

use RuntimeException;

/** Erreur de protocole JSON-RPC (méthode inconnue, outil inconnu, paramètres invalides). */
class McpError extends RuntimeException {}
