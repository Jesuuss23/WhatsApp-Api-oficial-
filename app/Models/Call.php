<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una llamada telefónica (entrante o saliente) por la cuenta del cliente. */
class Call extends Model
{
    public const OUTCOMES = [
        'in_progress' => 'En curso',
        'answered' => 'Atendida',
        'missed' => 'Perdida',
        'voicemail' => 'Buzón de voz',
        'busy' => 'Ocupado',
        'failed' => 'Fallida',
    ];

    /** Estados finales que manda Twilio. */
    public const FINAL_STATUSES = ['completed', 'busy', 'no-answer', 'failed', 'canceled'];

    protected $fillable = [
        'provider', 'provider_sid', 'provider_account_sid', 'telephony_number_id', 'contact_id', 'user_id', 'direction',
        'from', 'to', 'status', 'outcome', 'answered_by', 'caller_city', 'caller_country',
        'started_at', 'answered_at', 'ended_at', 'duration', 'talk_seconds',
        'price', 'price_unit', 'price_checked_at',
        'voicemail_sid', 'voicemail_url', 'voicemail_path', 'voicemail_duration',
        'recording_sid', 'recording_url', 'recording_path', 'recording_duration', 'transcript', 'summary', 'transcribed_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'answered_at' => 'datetime',
        'ended_at' => 'datetime',
        'price_checked_at' => 'datetime',
        'duration' => 'integer',
        'talk_seconds' => 'integer',
        'price' => 'float',
        'voicemail_duration' => 'integer',
        'recording_duration' => 'integer',
        'transcribed_at' => 'datetime',
    ];

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function number()
    {
        return $this->belongsTo(TelephonyNumber::class, 'telephony_number_id');
    }

    /** Quién puede escuchar la grabación: con «calls.recordings», o el agente que la atendió. */
    public function recordingVisibleTo(User $user): bool
    {
        return $user->can('calls.recordings') || ($this->user_id !== null && $this->user_id === $user->id);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINAL_STATUSES, true);
    }

    /** Número del cliente (el otro lado de la llamada). */
    public function customerNumber(): string
    {
        return $this->direction === 'outbound' ? $this->to : $this->from;
    }
}
