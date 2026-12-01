<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property string $tracking_code
 * @property string $name
 * @property string|null $first_name
 * @property string|null $middle_name
 * @property string|null $last_name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property Carbon $date_of_birth
 * @property string|null $student_number
 * @property int|null $academic_program_id
 * @property int|null $graduation_year
 * @property string|null $message
 * @property string|null $id_document_type
 * @property string|null $id_document_disk
 * @property string|null $id_document_path
 * @property string|null $id_document_original_name
 * @property string|null $id_document_mime_type
 * @property string|null $selfie_document_path
 * @property string|null $selfie_document_original_name
 * @property string|null $selfie_document_mime_type
 * @property Carbon|null $evidence_purged_at
 * @property string $status
 * @property string $risk_level
 * @property array<int, string>|null $risk_flags
 * @property int|null $reviewed_by_user_id
 * @property Carbon|null $reviewed_at
 * @property string|null $review_note
 * @property bool $identity_verified_attestation
 * @property string|null $resolution_action
 * @property int|null $resolved_alumni_profile_id
 * @property string|null $credential_delivery_method
 * @property string|null $released_username
 * @property string|null $released_password
 * @property string|null $claim_token_hash
 * @property Carbon|null $claim_token_expires_at
 * @property Carbon|null $claimed_at
 * @property string|null $previous_email_snapshot
 * @property string|null $submitted_ip
 */
#[Fillable([
    'tracking_code',
    'name',
    'first_name',
    'middle_name',
    'last_name',
    'email',
    'email_verified_at',
    'date_of_birth',
    'student_number',
    'academic_program_id',
    'graduation_year',
    'message',
    'id_document_type',
    'id_document_disk',
    'id_document_path',
    'id_document_original_name',
    'id_document_mime_type',
    'selfie_document_path',
    'selfie_document_original_name',
    'selfie_document_mime_type',
    'evidence_purged_at',
    'status',
    'risk_level',
    'risk_flags',
    'reviewed_by_user_id',
    'reviewed_at',
    'review_note',
    'identity_verified_attestation',
    'resolution_action',
    'resolved_alumni_profile_id',
    'credential_delivery_method',
    'released_username',
    'released_password',
    'claim_token_hash',
    'claim_token_expires_at',
    'claimed_at',
    'previous_email_snapshot',
    'submitted_ip',
])]
#[Hidden([
    'released_password',
    'claim_token_hash',
    'id_document_path',
    'selfie_document_path',
    'submitted_ip',
])]
class AlumniRegistrationAssistanceRequest extends Model
{
    private const TRACKING_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (blank($model->tracking_code)) {
                $model->tracking_code = self::generateUniqueTrackingCode();
            }
        });
    }

    public static function generateUniqueTrackingCode(): string
    {
        $year = now()->format('Y');
        $alphabetLength = strlen(self::TRACKING_ALPHABET);

        do {
            $token = '';
            for ($i = 0; $i < 8; $i++) {
                $token .= self::TRACKING_ALPHABET[random_int(0, $alphabetLength - 1)];
            }
            $candidate = "CLM-{$year}-{$token}";
        } while (self::query()->where('tracking_code', $candidate)->exists());

        return $candidate;
    }

    /**
     * @return BelongsTo<AcademicProgram, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(AcademicProgram::class, 'academic_program_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * @return BelongsTo<AlumniProfile, $this>
     */
    public function resolvedProfile(): BelongsTo
    {
        return $this->belongsTo(AlumniProfile::class, 'resolved_alumni_profile_id');
    }

    public function hasIdEvidence(): bool
    {
        if (blank($this->id_document_path) || $this->evidence_purged_at !== null) {
            return false;
        }

        return Storage::disk($this->id_document_disk ?: 'local')->exists($this->id_document_path);
    }

    public function hasSelfieEvidence(): bool
    {
        if (blank($this->selfie_document_path) || $this->evidence_purged_at !== null) {
            return false;
        }

        return Storage::disk($this->id_document_disk ?: 'local')->exists($this->selfie_document_path);
    }

    public function hasActiveClaimToken(): bool
    {
        return filled($this->claim_token_hash)
            && $this->claimed_at === null
            && $this->claim_token_expires_at !== null
            && $this->claim_token_expires_at->isFuture();
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'date_of_birth' => 'date:Y-m-d',
            'graduation_year' => 'integer',
            'evidence_purged_at' => 'datetime',
            'risk_flags' => 'array',
            'reviewed_at' => 'datetime',
            'identity_verified_attestation' => 'boolean',
            'released_password' => 'encrypted',
            'claim_token_expires_at' => 'datetime',
            'claimed_at' => 'datetime',
        ];
    }
}
