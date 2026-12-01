<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'claimed_at')) {
                $table->timestamp('claimed_at')->nullable()->after('email_verified_at');
            }
        });

        Schema::table('alumni_registration_assistance_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'tracking_code')) {
                $table->string('tracking_code', 24)->nullable()->after('id');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'email_verified_at')) {
                $table->timestamp('email_verified_at')->nullable()->after('email');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'id_document_type')) {
                $table->string('id_document_type', 40)->nullable()->after('message');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'id_document_disk')) {
                $table->string('id_document_disk', 20)->nullable()->after('id_document_type');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'id_document_path')) {
                $table->string('id_document_path')->nullable()->after('id_document_disk');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'id_document_original_name')) {
                $table->string('id_document_original_name')->nullable()->after('id_document_path');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'id_document_mime_type')) {
                $table->string('id_document_mime_type', 100)->nullable()->after('id_document_original_name');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'selfie_document_path')) {
                $table->string('selfie_document_path')->nullable()->after('id_document_mime_type');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'selfie_document_original_name')) {
                $table->string('selfie_document_original_name')->nullable()->after('selfie_document_path');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'selfie_document_mime_type')) {
                $table->string('selfie_document_mime_type', 100)->nullable()->after('selfie_document_original_name');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'evidence_purged_at')) {
                $table->timestamp('evidence_purged_at')->nullable()->after('selfie_document_mime_type');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'risk_level')) {
                $table->string('risk_level', 24)->default('low')->after('status');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'risk_flags')) {
                $table->json('risk_flags')->nullable()->after('risk_level');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'identity_verified_attestation')) {
                $table->boolean('identity_verified_attestation')->default(false)->after('review_note');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'claim_token_hash')) {
                $table->string('claim_token_hash', 64)->nullable()->after('released_password');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'claim_token_expires_at')) {
                $table->timestamp('claim_token_expires_at')->nullable()->after('claim_token_hash');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'claimed_at')) {
                $table->timestamp('claimed_at')->nullable()->after('claim_token_expires_at');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'previous_email_snapshot')) {
                $table->string('previous_email_snapshot')->nullable()->after('claimed_at');
            }
            if (! Schema::hasColumn('alumni_registration_assistance_requests', 'submitted_ip')) {
                $table->string('submitted_ip', 45)->nullable()->after('previous_email_snapshot');
            }
        });

        // Backfill non-enumerable tracking codes and wipe any legacy stored plaintext/encrypted passwords
        $existingRows = DB::table('alumni_registration_assistance_requests')
            ->whereNull('tracking_code')
            ->get(['id', 'created_at']);

        foreach ($existingRows as $row) {
            $year = $row->created_at ? substr((string) $row->created_at, 0, 4) : date('Y');
            do {
                $candidate = sprintf('CLM-%s-%s', $year, Str::upper(Str::random(8)));
            } while (DB::table('alumni_registration_assistance_requests')->where('tracking_code', $candidate)->exists());

            DB::table('alumni_registration_assistance_requests')
                ->where('id', $row->id)
                ->update(['tracking_code' => $candidate]);
        }

        DB::table('alumni_registration_assistance_requests')
            ->whereNotNull('released_password')
            ->update(['released_password' => null]);

        Schema::table('alumni_registration_assistance_requests', function (Blueprint $table) {
            $table->unique('tracking_code', 'alumni_reg_assistance_tracking_code_unique');
        });

        if (! Schema::hasTable('registration_assistance_otps')) {
            Schema::create('registration_assistance_otps', function (Blueprint $table) {
                $table->id();
                $table->string('email')->index();
                $table->string('purpose', 32)->default('submit_claim');
                $table->string('code_hash');
                $table->string('verified_token_hash', 64)->nullable()->index();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('expires_at');
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('consumed_at')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_assistance_otps');

        Schema::table('alumni_registration_assistance_requests', function (Blueprint $table) {
            $table->dropUnique('alumni_reg_assistance_tracking_code_unique');

            $columns = array_values(array_filter([
                'tracking_code',
                'email_verified_at',
                'id_document_type',
                'id_document_disk',
                'id_document_path',
                'id_document_original_name',
                'id_document_mime_type',
                'selfie_document_path',
                'selfie_document_original_name',
                'selfie_document_mime_type',
                'evidence_purged_at',
                'risk_level',
                'risk_flags',
                'identity_verified_attestation',
                'claim_token_hash',
                'claim_token_expires_at',
                'claimed_at',
                'previous_email_snapshot',
                'submitted_ip',
            ], fn (string $col) => Schema::hasColumn('alumni_registration_assistance_requests', $col)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'claimed_at')) {
                $table->dropColumn('claimed_at');
            }
        });
    }
};

