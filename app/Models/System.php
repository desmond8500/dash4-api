<?php

namespace App\Models;

use App\Models\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Catalogue des systèmes (vidéosurveillance, alarme, détection incendie, contrôle d'accès…), avec ses documents de référence. */
#[Fillable(['name', 'icon', 'description'])]
class System extends Model
{
    use HasAttachments, SoftDeletes;
}
