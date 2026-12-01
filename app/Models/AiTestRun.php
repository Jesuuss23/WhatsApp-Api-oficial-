<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Resultado de correr las conversaciones de prueba contra un prompt. */
class AiTestRun extends Model
{
    protected $fillable = ['sections_hash', 'prompt_version_id', 'results', 'passed', 'failed', 'cost', 'model', 'created_by'];

    protected $casts = [
        'results' => 'array',
        'cost' => 'float',
    ];

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function ok(): bool
    {
        return $this->failed === 0 && $this->passed > 0;
    }
}
