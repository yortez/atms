import { useState, type FormEvent } from 'react';
import {
    AlertTriangle,
    CheckCircle2,
    ExternalLink,
    FileCheck,
    Lock,
    MailCheck,
    ShieldAlert,
    ShieldCheck,
} from 'lucide-react';
import { toast } from 'sonner';
import { useApiResource } from '@/hooks/use-api-resource';
import { ApiError, apiRequest, type ApiEnvelope } from '@/lib/api';
import type {
    AcademicProgram,
    RegistrationAssistanceRequest,
} from '@/types/alumni';

import { EmptyState, ErrorState, LoadingState } from './shared';

type RegistrationAssistanceIndexResponse = {
    data:
        | RegistrationAssistanceRequest[]
        | {
              data?: RegistrationAssistanceRequest[];
          };
    meta?: {
        can_approve_escalations?: boolean;
    };
};

const ID_TYPE_LABELS: Record<string, string> = {
    school_id: 'SEAIT Student / Alumni ID',
    diploma_tor: 'SEAIT Diploma / Official TOR',
    national_id: 'PhilSys National ID',
    drivers_license: "Driver's License",
    passport: 'Philippine Passport',
    prc_id: 'PRC License ID',
    other_gov_id: 'Government Valid ID',
};

const RISK_FLAG_LABELS: Record<string, string> = {
    account_already_claimed: 'Account Already Actively Claimed',
    competing_claim_requests: 'Competing Claims for Same Graduate',
    multiple_identities_from_source: 'Multiple Graduates Claimed from Same Source',
    unimported_graduate_record: 'Unimported Graduate Record',
    name_discrepancy: 'Name Discrepancy vs Masterlist',
    dob_discrepancy: 'Birthdate Mismatch vs Masterlist',
    cohort_discrepancy: 'Program / Batch Discrepancy',
    new_unrecognized_email: 'Different Email vs Masterlist',
};

export function RegistrationAssistanceQueue() {
    const [statusFilter, setStatusFilter] = useState<
        'pending' | 'reviewed' | 'needs_more_information' | 'rejected' | 'all'
    >('pending');
    const [search, setSearch] = useState('');
    const resource = useApiResource<RegistrationAssistanceIndexResponse>(
        `/api/registration-assistance?status=${statusFilter}`,
    );
    const programsResource = useApiResource<ApiEnvelope<AcademicProgram[]>>('/api/programs');
    const programs = programsResource.data?.data ?? [];
    const canApproveEscalations = resource.data?.meta?.can_approve_escalations ?? false;

    const [selectedRequest, setSelectedRequest] = useState<RegistrationAssistanceRequest | null>(
        null,
    );
    const [reviewStatus, setReviewStatus] = useState<
        'reviewed' | 'needs_more_information' | 'rejected'
    >('reviewed');
    const [resolutionAction, setResolutionAction] = useState<
        'sync_record' | 'create_record' | 'provision_account' | 'manual_review'
    >('provision_account');
    const [overrideProgramId, setOverrideProgramId] = useState<string>('');
    const [overrideGradYear, setOverrideGradYear] = useState<string>('');
    const [studentNumberInput, setStudentNumberInput] = useState<string>('');
    const [identityAttested, setIdentityAttested] = useState(false);
    const [reviewNote, setReviewNote] = useState('');
    const [submitting, setSubmitting] = useState(false);

    function openReviewModal(
        request: RegistrationAssistanceRequest,
        defaultStatus: 'reviewed' | 'needs_more_information' | 'rejected',
    ) {
        const isEscalatedLocked =
            Boolean(request.registrar_match?.escalated_to_admin) && !canApproveEscalations;
        const effectiveStatus =
            isEscalatedLocked && defaultStatus === 'reviewed'
                ? 'needs_more_information'
                : defaultStatus;

        setSelectedRequest(request);
        setReviewStatus(effectiveStatus);
        const recommended = request.registrar_match?.recommended_action ?? 'provision_account';
        setResolutionAction(recommended);
        setOverrideProgramId(
            request.academic_program_id
                ? String(request.academic_program_id)
                : request.registrar_match?.profile?.program_id
                    ? String(request.registrar_match.profile.program_id)
                    : '',
        );
        setOverrideGradYear(
            request.graduation_year
                ? String(request.graduation_year)
                : request.registrar_match?.profile?.graduation_year
                    ? String(request.registrar_match.profile.graduation_year)
                    : '',
        );
        const existingSn =
            request.student_number || request.registrar_match?.profile?.student_number || '';
        setStudentNumberInput(existingSn);
        setIdentityAttested(Boolean(request.identity_verified_attestation));

        if (effectiveStatus === 'reviewed') {
            setReviewNote(
                request.review_note ||
                    (recommended === 'create_record'
                        ? 'Verified submitted Valid ID & Selfie. Created official alumni profile and sent a 24-hour Set-Password activation link.'
                        : recommended === 'sync_record'
                            ? 'Verified Valid ID & Selfie against Registrar records, synchronized details, and sent a 24-hour Set-Password activation link.'
                            : 'Identity verified via Valid ID against official Registrar records. Sent a 24-hour Set-Password activation link to your verified email.'),
            );
        } else if (effectiveStatus === 'needs_more_information') {
            setReviewNote(
                request.review_note ||
                    'Please upload a clear Selfie holding your Valid ID via the Status Checker so we can complete identity verification.',
            );
        } else {
            setReviewNote(request.review_note || '');
        }
    }

    async function handleReviewSubmit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        if (!selectedRequest) return;

        setSubmitting(true);
        try {
            await apiRequest(`/api/registration-assistance/${selectedRequest.id}`, {
                method: 'PATCH',
                body: {
                    status: reviewStatus,
                    identity_verified_attestation:
                        reviewStatus === 'reviewed' ? identityAttested : false,
                    resolution_action:
                        reviewStatus === 'reviewed' ? resolutionAction : 'manual_review',
                    academic_program_id: overrideProgramId ? Number(overrideProgramId) : null,
                    graduation_year: overrideGradYear ? Number(overrideGradYear) : null,
                    student_number: studentNumberInput.trim() || undefined,
                    review_note: reviewNote || null,
                },
            });
            toast.success(
                reviewStatus === 'reviewed'
                    ? 'Claim approved and 24-hour Set-Password link emailed.'
                    : 'Claim review status updated.',
            );
            setSelectedRequest(null);
            setIdentityAttested(false);
            setReviewNote('');
            resource.reload();
        } catch (err) {
            toast.error(err instanceof ApiError ? err.message : 'Failed to update request.');
        } finally {
            setSubmitting(false);
        }
    }

    const rawPayload = resource.data?.data;
    const allItems: RegistrationAssistanceRequest[] = Array.isArray(rawPayload)
        ? rawPayload
        : Array.isArray(rawPayload?.data)
            ? rawPayload.data
            : [];
    const items = allItems.filter((item) => {
        if (!search.trim()) return true;
        const q = search.trim().toLowerCase();
        return (
            (item.tracking_code ?? '').toLowerCase().includes(q) ||
            item.name.toLowerCase().includes(q) ||
            (item.student_number ?? '').toLowerCase().includes(q) ||
            (item.last_name ?? '').toLowerCase().includes(q) ||
            (item.first_name ?? '').toLowerCase().includes(q) ||
            item.email.toLowerCase().includes(q)
        );
    });

    function getMatchBadge(match?: RegistrationAssistanceRequest['registrar_match']) {
        if (!match) return null;
        switch (match.match_status) {
            case 'not_found':
                return {
                    label: 'No Registrar Record Found',
                    className: 'bg-[#fef2f2] text-[#991b1b] border-[#fecaca]',
                };
            case 'already_claimed':
                return {
                    label: 'Already Actively Claimed · Escalated',
                    className: 'bg-[#fef2f2] text-[#991b1b] border-[#fecaca]',
                };
            case 'dob_mismatch':
                return {
                    label: 'Birthdate Mismatch',
                    className: 'bg-[#fffbeb] text-[#92400e] border-[#fde68a]',
                };
            case 'name_mismatch':
                return {
                    label: 'Name Discrepancy',
                    className: 'bg-[#fffbeb] text-[#92400e] border-[#fde68a]',
                };
            case 'multiple_mismatches':
                return {
                    label: 'Name & Birthdate Mismatch',
                    className: 'bg-[#fef2f2] text-[#991b1b] border-[#fecaca]',
                };
            case 'ready_to_claim':
                return {
                    label: 'Registrar Match · Verify ID',
                    className: 'bg-[#edf7ee] text-[#1f5130] border-[#bbf7d0]',
                };
            default:
                return null;
        }
    }

    function getRiskBadge(level?: 'low' | 'elevated' | 'high_escalation') {
        switch (level) {
            case 'high_escalation':
                return {
                    label: 'High Risk · Admin / Alumni Coord Only',
                    className: 'border-red-300 bg-red-50 text-red-900',
                };
            case 'elevated':
                return {
                    label: 'Elevated Review',
                    className: 'border-amber-300 bg-amber-50 text-amber-900',
                };
            default:
                return {
                    label: 'Low Risk',
                    className: 'border-emerald-200 bg-emerald-50 text-emerald-900',
                };
        }
    }

    function getStatusPill(status: RegistrationAssistanceRequest['status']) {
        switch (status) {
            case 'pending':
                return { label: 'Pending Review', className: 'bg-[#fffbeb] text-[#92400e]' };
            case 'reviewed':
                return { label: 'Approved · Link Sent', className: 'bg-[#edf7ee] text-[#1f5130]' };
            case 'needs_more_information':
                return { label: 'Needs More Info', className: 'bg-[#eff6ff] text-[#1e40af]' };
            case 'rejected':
                return { label: 'Rejected', className: 'bg-[#fef2f2] text-[#991b1b]' };
        }
    }

    const modalMatch = selectedRequest?.registrar_match;
    const modalEscalatedLocked = Boolean(modalMatch?.escalated_to_admin) && !canApproveEscalations;
    const modalMissingRequiredEvidence =
        reviewStatus === 'reviewed' &&
        resolutionAction !== 'manual_review' &&
        (!selectedRequest?.has_id_document ||
            (Boolean(modalMatch?.requires_selfie) && !selectedRequest?.has_selfie_document));

    return (
        <div className="space-y-4">
            {/* Filter & Search Toolbar */}
            <div className="flex flex-col justify-between gap-3 rounded-2xl border border-[#e9ebe5] bg-white p-4 sm:flex-row sm:items-center">
                <div className="flex flex-wrap items-center gap-1.5">
                    {(
                        [
                            { value: 'pending', label: 'Pending' },
                            { value: 'needs_more_information', label: 'Needs Info' },
                            { value: 'reviewed', label: 'Resolved' },
                            { value: 'rejected', label: 'Rejected' },
                            { value: 'all', label: 'All History' },
                        ] as const
                    ).map((tab) => (
                        <button
                            key={tab.value}
                            type="button"
                            onClick={() => setStatusFilter(tab.value)}
                            className={`rounded-xl px-3 py-1.5 text-xs font-semibold transition ${
                                statusFilter === tab.value
                                    ? 'bg-[#2b5139] text-white shadow-xs'
                                    : 'bg-[#f4f6f2] text-[#526051] hover:bg-[#e9ede6]'
                            }`}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>
                <div className="w-full sm:w-64">
                    <input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Search CLM code, name, student #, email…"
                        className="h-9 w-full rounded-xl border border-[#dfe5dc] bg-[#fafbf9] px-3 text-xs text-[#29382e] outline-none focus:border-[#2b5139]"
                    />
                </div>
            </div>

            {resource.loading ? (
                <LoadingState />
            ) : resource.error ? (
                <ErrorState message={resource.error} />
            ) : !items.length ? (
                <EmptyState>
                    {`No ${statusFilter === 'all' ? '' : `${statusFilter.replace(/_/g, ' ')} `}registration assistance requests found.`}
                </EmptyState>
            ) : (
                <div className="grid gap-3">
                    {items.map((request) => {
                        const match = request.registrar_match;
                        const matchBadge = getMatchBadge(match);
                        const riskBadge = getRiskBadge(match?.risk_level ?? request.risk_level);
                        const statusPill = getStatusPill(request.status);
                        const officialProfile = match?.profile;
                        const isEscalatedLocked =
                            Boolean(match?.escalated_to_admin) && !canApproveEscalations;
                        const activeFlags = match?.risk_flags ?? request.risk_flags ?? [];

                        return (
                            <article
                                key={request.id}
                                className="rounded-2xl border border-[#e9ebe5] bg-white p-4 sm:p-5"
                            >
                                <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                                    <div className="flex-1 space-y-2.5">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="rounded bg-[#f4f6f2] px-2 py-0.5 font-mono text-[10px] font-bold text-[#29382e]">
                                                {request.tracking_code || `#${request.id}`}
                                            </span>
                                            <h3 className="text-sm font-semibold text-[#29382e]">
                                                {request.name}
                                            </h3>
                                            {(request.student_number ||
                                                officialProfile?.student_number) && (
                                                <span className="rounded bg-[#edf2eb] px-2 py-0.5 text-[10px] font-semibold text-[#305338]">
                                                    {request.student_number ||
                                                        officialProfile?.student_number}
                                                </span>
                                            )}
                                            {request.released_username && (
                                                <span className="rounded bg-[#e6f4ea] px-2 py-0.5 font-mono text-[10px] font-semibold text-[#1f5130]">
                                                    @{request.released_username}
                                                </span>
                                            )}
                                            <span
                                                className={`rounded-full px-2.5 py-0.5 text-[10px] font-semibold ${statusPill.className}`}
                                            >
                                                {statusPill.label}
                                            </span>
                                            <span
                                                className={`rounded-full border px-2.5 py-0.5 text-[10px] font-semibold ${riskBadge.className}`}
                                            >
                                                {riskBadge.label}
                                            </span>
                                            {matchBadge && (
                                                <span
                                                    className={`rounded-full border px-2.5 py-0.5 text-[10px] font-semibold ${matchBadge.className}`}
                                                >
                                                    {matchBadge.label}
                                                </span>
                                            )}
                                        </div>

                                        {/* Verification & Trust Signals */}
                                        <div className="flex flex-wrap items-center gap-2 text-[11px]">
                                            {request.is_email_verified ? (
                                                <span className="inline-flex items-center gap-1 rounded-md bg-emerald-50 px-2 py-0.5 font-medium text-emerald-800">
                                                    <MailCheck className="size-3" />
                                                    Inbox Activated ({request.email})
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center gap-1 rounded-md bg-[#f4f6f2] px-2 py-0.5 font-medium text-[#3b473d]">
                                                    Delivery Email: {request.email}
                                                </span>
                                            )}

                                            {match?.email_matches_masterlist && (
                                                <span className="inline-flex items-center gap-1 rounded-md bg-teal-50 px-2 py-0.5 font-medium text-teal-800">
                                                    <CheckCircle2 className="size-3" />
                                                    Matches Masterlist Email
                                                </span>
                                            )}

                                            {request.has_id_document ? (
                                                <a
                                                    href={`/api/registration-assistance/${request.id}/evidence/id`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 rounded-md border border-[#cfe0d2] bg-[#f4f9f5] px-2 py-0.5 font-semibold text-[#1f5130] hover:bg-[#e6f3e9]"
                                                >
                                                    <FileCheck className="size-3" />
                                                    View Valid ID (
                                                    {ID_TYPE_LABELS[
                                                        request.id_document_type ?? ''
                                                    ] ?? 'ID Proof'}
                                                    )
                                                    <ExternalLink className="size-2.5" />
                                                </a>
                                            ) : request.evidence_purged ? (
                                                <span className="rounded-md bg-zinc-100 px-2 py-0.5 text-zinc-600">
                                                    ID Purged (30-Day Retention)
                                                </span>
                                            ) : (
                                                <span className="rounded-md bg-red-50 px-2 py-0.5 font-medium text-red-800">
                                                    No Valid ID Uploaded
                                                </span>
                                            )}

                                            {request.has_selfie_document && (
                                                <a
                                                    href={`/api/registration-assistance/${request.id}/evidence/selfie`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 rounded-md border border-[#cfe0d2] bg-[#f4f9f5] px-2 py-0.5 font-semibold text-[#1f5130] hover:bg-[#e6f3e9]"
                                                >
                                                    <ShieldCheck className="size-3" />
                                                    View Selfie-with-ID
                                                    <ExternalLink className="size-2.5" />
                                                </a>
                                            )}

                                            {match?.requires_selfie &&
                                                !request.has_selfie_document &&
                                                request.status !== 'reviewed' && (
                                                    <span className="inline-flex items-center gap-1 rounded-md bg-amber-100 px-2 py-0.5 font-semibold text-amber-900">
                                                        <AlertTriangle className="size-3" />
                                                        Selfie-with-ID Required
                                                    </span>
                                                )}
                                        </div>

                                        {activeFlags.length > 0 && (
                                            <div className="flex flex-wrap gap-1.5">
                                                {activeFlags.map((flag) => (
                                                    <span
                                                        key={flag}
                                                        className="rounded border border-amber-200 bg-amber-50/80 px-2 py-0.5 text-[10px] font-medium text-amber-900"
                                                    >
                                                        ⚑ {RISK_FLAG_LABELS[flag] ?? flag}
                                                    </span>
                                                ))}
                                            </div>
                                        )}

                                        {/* Registrar Diagnostic & Side-by-Side Comparison */}
                                        {match && (
                                            <div className="rounded-xl border border-[#e5ebe2] bg-[#f9fbf8] p-3 text-xs">
                                                <p className="font-medium text-[#2c3d30]">
                                                    Registrar Diagnostic:{' '}
                                                    <span className="font-normal text-[#4f5d50]">
                                                        {match.summary}
                                                    </span>
                                                </p>
                                                {officialProfile && (
                                                    <div className="mt-2 grid gap-2 border-t border-[#e5ebe2] pt-2 sm:grid-cols-2">
                                                        <div>
                                                            <p className="text-[10px] font-semibold tracking-wider text-[#6e7b6e] uppercase">
                                                                Submitted Claim Details
                                                            </p>
                                                            <p className="mt-0.5 text-[#29382e]">
                                                                Name:{' '}
                                                                <span className="font-medium">
                                                                    {request.last_name
                                                                        ? `${request.last_name}, ${request.first_name ?? ''} ${request.middle_name ?? ''}`.trim()
                                                                        : request.name}
                                                                </span>
                                                            </p>
                                                            <p className="text-[#29382e]">
                                                                Birthdate:{' '}
                                                                <span className="font-medium">
                                                                    {String(
                                                                        request.date_of_birth ?? '',
                                                                    ).slice(0, 10)}
                                                                </span>
                                                            </p>
                                                            <p className="text-[#29382e]">
                                                                Program/Batch:{' '}
                                                                <span className="font-medium">
                                                                    {request.program?.code ??
                                                                        'Unassigned'}
                                                                    {request.graduation_year
                                                                        ? ` (${request.graduation_year})`
                                                                        : ''}
                                                                </span>
                                                            </p>
                                                            <p className="text-[#29382e]">
                                                                Submitted Email:{' '}
                                                                <span className="font-medium">
                                                                    {request.email}
                                                                </span>
                                                            </p>
                                                        </div>
                                                        <div>
                                                            <p className="text-[10px] font-semibold tracking-wider text-[#6e7b6e] uppercase">
                                                                Official Registrar Record (#
                                                                {officialProfile.id})
                                                            </p>
                                                            <p className="mt-0.5 text-[#29382e]">
                                                                Name:{' '}
                                                                <span
                                                                    className={`font-medium ${
                                                                        officialProfile.name.toLowerCase() !==
                                                                        request.name.toLowerCase()
                                                                            ? 'text-[#b45309] underline'
                                                                            : ''
                                                                    }`}
                                                                >
                                                                    {officialProfile.name}
                                                                </span>
                                                            </p>
                                                            <p className="text-[#29382e]">
                                                                Student No. / Username:{' '}
                                                                <span className="font-mono font-semibold text-[#1f5130]">
                                                                    {officialProfile.student_number ??
                                                                        '—'}
                                                                    {officialProfile.username
                                                                        ? ` · ${officialProfile.username}`
                                                                        : ''}
                                                                </span>
                                                            </p>
                                                            <p className="text-[#29382e]">
                                                                Birthdate:{' '}
                                                                <span
                                                                    className={`font-medium ${
                                                                        String(
                                                                            officialProfile.date_of_birth ??
                                                                                '',
                                                                        ).slice(0, 10) !==
                                                                        String(
                                                                            request.date_of_birth ??
                                                                                '',
                                                                        ).slice(0, 10)
                                                                            ? 'text-[#b45309] underline'
                                                                            : ''
                                                                    }`}
                                                                >
                                                                    {officialProfile.date_of_birth ??
                                                                        'Not set'}
                                                                </span>
                                                            </p>
                                                            <p className="text-[#29382e]">
                                                                Account Status:{' '}
                                                                <span
                                                                    className={`font-semibold ${
                                                                        officialProfile.is_claimed
                                                                            ? 'text-red-700'
                                                                            : 'text-[#1f5130]'
                                                                    }`}
                                                                >
                                                                    {officialProfile.is_claimed
                                                                        ? `Actively Claimed (${officialProfile.email})`
                                                                        : officialProfile.is_preprovisioned
                                                                            ? 'Pre-provisioned (Unclaimed)'
                                                                            : 'No User Provisioned Yet'}
                                                                </span>
                                                            </p>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        )}

                                        {request.message && (
                                            <p className="rounded-xl bg-[#fafbf9] p-3 text-xs leading-5 text-[#526051]">
                                                <span className="font-semibold text-[#3b473d]">
                                                    Applicant note:
                                                </span>{' '}
                                                "{request.message}"
                                            </p>
                                        )}

                                        {request.reviewed_at && (
                                            <div className="rounded-xl border border-[#e3eae0] bg-[#f4f7f3] px-3 py-2 text-xs text-[#435245]">
                                                <p className="font-semibold text-[#29382e]">
                                                    Reviewed{' '}
                                                    {new Date(request.reviewed_at).toLocaleString()}
                                                    {request.reviewed_by
                                                        ? ` by ${request.reviewed_by.name}`
                                                        : ''}
                                                    {request.is_claimed_via_link
                                                        ? ' · Activated by Alumnus'
                                                        : request.claim_link_active
                                                            ? ' · 24h Claim Link Active'
                                                            : ''}
                                                </p>
                                                {request.review_note && (
                                                    <p className="mt-0.5 text-[#526051]">
                                                        {request.review_note}
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    <div className="flex shrink-0 flex-col items-end gap-2 sm:flex-row sm:items-center">
                                        {isEscalatedLocked ? (
                                            <span className="inline-flex items-center gap-1 rounded-xl border border-red-200 bg-red-50 px-3 py-1.5 text-[11px] font-semibold text-red-900">
                                                <ShieldAlert className="size-3.5" />
                                                Escalated to Alumni Coord / Admin
                                            </span>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={() => openReviewModal(request, 'reviewed')}
                                                className="rounded-xl bg-[#2b5139] px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs hover:bg-[#22442e]"
                                            >
                                                {request.status === 'reviewed'
                                                    ? 'Re-issue / Update'
                                                    : 'Verify & Approve'}
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() =>
                                                openReviewModal(request, 'needs_more_information')
                                            }
                                            className="rounded-xl border border-[#d2ddd0] bg-white px-3 py-1.5 text-xs font-medium text-[#435245] hover:bg-[#f4f6f2]"
                                        >
                                            Ask Selfie / Reject
                                        </button>
                                    </div>
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}

            {selectedRequest && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/45 p-4">
                    <div className="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-2xl border border-[#e3e7df] bg-white p-5 shadow-xl">
                        <div className="flex items-start justify-between">
                            <div>
                                <h3 className="text-sm font-semibold text-[#29382e]">
                                    Verify Identity Claim ({selectedRequest.tracking_code})
                                </h3>
                                <p className="mt-0.5 text-xs text-[#70796e]">
                                    {selectedRequest.name} · {selectedRequest.email}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setSelectedRequest(null)}
                                className="rounded-lg p-1 text-[#838c81] hover:bg-[#f2f4f0]"
                            >
                                ✕
                            </button>
                        </div>

                        {/* Evidence Preview Box */}
                        <div className="mt-3 space-y-2 rounded-xl border border-[#dfe7dc] bg-[#f8faf7] p-3 text-xs">
                            <p className="font-semibold text-[#29382e]">
                                Uploaded Identity Proof (Private Storage)
                            </p>
                            <div className="grid gap-2.5 sm:grid-cols-2">
                                <div className="rounded-lg border border-[#d6dfd2] bg-white p-2.5">
                                    <p className="text-[10px] font-semibold text-[#5c685b] uppercase">
                                        {ID_TYPE_LABELS[selectedRequest.id_document_type ?? ''] ??
                                            'Valid ID Document'}
                                    </p>
                                    {selectedRequest.has_id_document ? (
                                        <div className="mt-1.5 space-y-1.5">
                                            {selectedRequest.id_document_mime_type?.startsWith(
                                                'image/',
                                            ) && (
                                                <img
                                                    src={`/api/registration-assistance/${selectedRequest.id}/evidence/id`}
                                                    alt="Submitted Valid ID"
                                                    className="h-28 w-full rounded border object-cover"
                                                />
                                            )}
                                            <a
                                                href={`/api/registration-assistance/${selectedRequest.id}/evidence/id`}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1 font-semibold text-[#1f5130] underline"
                                            >
                                                Open full Valid ID <ExternalLink className="size-3" />
                                            </a>
                                        </div>
                                    ) : (
                                        <p className="mt-1 text-red-700">No ID file available.</p>
                                    )}
                                </div>

                                <div className="rounded-lg border border-[#d6dfd2] bg-white p-2.5">
                                    <p className="text-[10px] font-semibold text-[#5c685b] uppercase">
                                        Selfie Holding Valid ID
                                    </p>
                                    {selectedRequest.has_selfie_document ? (
                                        <div className="mt-1.5 space-y-1.5">
                                            <img
                                                src={`/api/registration-assistance/${selectedRequest.id}/evidence/selfie`}
                                                alt="Submitted Selfie with ID"
                                                className="h-28 w-full rounded border object-cover"
                                            />
                                            <a
                                                href={`/api/registration-assistance/${selectedRequest.id}/evidence/selfie`}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1 font-semibold text-[#1f5130] underline"
                                            >
                                                Open full Selfie <ExternalLink className="size-3" />
                                            </a>
                                        </div>
                                    ) : (
                                        <p className="mt-1 text-[#70796e]">
                                            {modalMatch?.requires_selfie
                                                ? 'Required for this high-risk claim — choose "Request more information" below.'
                                                : 'Not required for low-risk claim (not attached).'}
                                        </p>
                                    )}
                                </div>
                            </div>
                        </div>

                        {modalMatch?.profile?.is_claimed && (
                            <div className="mt-3 rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-950">
                                <p className="font-bold">
                                    Account Takeover Protection · Already Claimed Account
                                </p>
                                <p className="mt-0.5 leading-relaxed">
                                    This graduate record is already actively claimed (
                                    <code className="font-mono">{modalMatch.profile.email}</code>).
                                    Approving recovery will issue a 24-hour Set-Password link to{' '}
                                    <code className="font-mono">{selectedRequest.email}</code>{' '}
                                    <strong>AND automatically email a Security Alert</strong> to the
                                    previous email on file.
                                </p>
                            </div>
                        )}

                        <form onSubmit={handleReviewSubmit} className="mt-4 space-y-3">
                            <label className="block text-xs font-medium text-[#4d5a4f]">
                                Decision outcome
                                <select
                                    value={reviewStatus}
                                    onChange={(e) => setReviewStatus(e.target.value as any)}
                                    className="mt-1 h-9 w-full rounded-lg border border-[#e3e7df] bg-white px-3 text-xs"
                                >
                                    {!modalEscalatedLocked && (
                                        <option value="reviewed">
                                            Approve & send 24-hour Set-Password link
                                        </option>
                                    )}
                                    <option value="needs_more_information">
                                        Request more information / Selfie-with-ID from applicant
                                    </option>
                                    <option value="rejected">
                                        Reject fraudulent or invalid claim
                                    </option>
                                </select>
                            </label>

                            {reviewStatus === 'reviewed' && (
                                <div className="space-y-3 rounded-xl border border-[#dfe7dc] bg-[#f8faf7] p-3.5">
                                    <label className="block text-xs font-semibold text-[#29382e]">
                                        Registrar Record Resolution Action
                                        <select
                                            value={resolutionAction}
                                            onChange={(e) =>
                                                setResolutionAction(e.target.value as any)
                                            }
                                            className="mt-1 h-9 w-full rounded-lg border border-[#d6dfd2] bg-white px-3 text-xs font-normal"
                                        >
                                            <option value="provision_account">
                                                Verify Official Record & Send 24h Claim Link (Keep
                                                official name/DOB)
                                            </option>
                                            <option value="sync_record">
                                                Synchronize Official Name/DOB with Verified ID & Send
                                                24h Claim Link
                                            </option>
                                            <option value="create_record">
                                                Create Official Alumni Record (Unimported graduate) &
                                                Send 24h Claim Link
                                            </option>
                                            <option value="manual_review">
                                                Mark Reviewed Only (Do not issue claim link)
                                            </option>
                                        </select>
                                    </label>

                                    {resolutionAction !== 'manual_review' && (
                                        <>
                                            <div className="grid gap-3 sm:grid-cols-3">
                                                <label className="block text-xs font-medium text-[#4d5a4f]">
                                                    Student Number
                                                    <input
                                                        type="text"
                                                        required={
                                                            resolutionAction === 'create_record' &&
                                                            !studentNumberInput.trim()
                                                        }
                                                        value={studentNumberInput}
                                                        onChange={(e) =>
                                                            setStudentNumberInput(e.target.value)
                                                        }
                                                        placeholder="e.g. 2020-00123"
                                                        className="mt-1 h-9 w-full rounded-lg border border-[#d6dfd2] bg-white px-2.5 font-mono text-xs uppercase"
                                                    />
                                                </label>
                                                <label className="block text-xs font-medium text-[#4d5a4f]">
                                                    Academic Program
                                                    <select
                                                        value={overrideProgramId}
                                                        onChange={(e) =>
                                                            setOverrideProgramId(e.target.value)
                                                        }
                                                        className="mt-1 h-9 w-full rounded-lg border border-[#d6dfd2] bg-white px-2.5 text-xs"
                                                    >
                                                        <option value="">Keep existing</option>
                                                        {programs.map((prog) => (
                                                            <option key={prog.id} value={prog.id}>
                                                                {prog.code} — {prog.name}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </label>
                                                <label className="block text-xs font-medium text-[#4d5a4f]">
                                                    Graduation Year
                                                    <input
                                                        type="number"
                                                        min={1950}
                                                        max={2100}
                                                        value={overrideGradYear}
                                                        onChange={(e) =>
                                                            setOverrideGradYear(e.target.value)
                                                        }
                                                        placeholder="e.g. 2024"
                                                        className="mt-1 h-9 w-full rounded-lg border border-[#d6dfd2] bg-white px-2.5 text-xs"
                                                    />
                                                </label>
                                            </div>

                                            <div className="flex items-start gap-2 rounded-lg border border-emerald-200 bg-white px-3 py-2 text-[11px] text-[#29382e]">
                                                <Lock className="mt-0.5 size-3.5 shrink-0 text-emerald-700" />
                                                <span>
                                                    <strong>Zero-Plaintext Delivery:</strong>{' '}
                                                    Username{' '}
                                                    <code className="font-mono font-bold text-[#1f5130]">
                                                        {modalMatch?.profile?.username ??
                                                            'auto-generated'}
                                                    </code>{' '}
                                                    + a single-use{' '}
                                                    <strong>24-hour Set-Password link</strong> will
                                                    be emailed to{' '}
                                                    <code className="font-mono">
                                                        {selectedRequest.email}
                                                    </code>
                                                    . No passwords are shown in Status Checker.
                                                </span>
                                            </div>

                                            {modalMissingRequiredEvidence && (
                                                <div className="rounded-lg border border-amber-300 bg-amber-50 p-2.5 text-xs text-amber-950">
                                                    Cannot approve yet: missing required Valid ID or
                                                    high-risk Selfie-with-ID. Switch decision to{' '}
                                                    <strong>Request more information</strong> so the
                                                    applicant can upload it.
                                                </div>
                                            )}

                                            <label className="flex cursor-pointer items-start gap-2.5 rounded-lg border border-[#cfe0d2] bg-white p-2.5 text-xs text-[#29382e]">
                                                <input
                                                    type="checkbox"
                                                    checked={identityAttested}
                                                    onChange={(e) =>
                                                        setIdentityAttested(e.target.checked)
                                                    }
                                                    className="mt-0.5 size-4 accent-[#2b5139]"
                                                    required
                                                />
                                                <span>
                                                    <strong>Reviewer Attestation:</strong> I have
                                                    inspected the applicant’s uploaded Valid ID
                                                    {modalMatch?.requires_selfie
                                                        ? ' and Selfie-with-ID'
                                                        : ''}{' '}
                                                    and confirmed their identity against official
                                                    SEAIT Registrar records.
                                                </span>
                                            </label>
                                        </>
                                    )}
                                </div>
                            )}

                            <label className="block text-xs font-medium text-[#4d5a4f]">
                                Review note (sent via email & visible in Status Checker)
                                <textarea
                                    rows={3}
                                    value={reviewNote}
                                    onChange={(e) => setReviewNote(e.target.value)}
                                    placeholder="Enter verification explanation or instructions for the applicant..."
                                    className="mt-1 w-full rounded-lg border border-[#e3e7df] p-2.5 text-xs outline-none focus:border-[#819981]"
                                />
                            </label>

                            <div className="flex items-center justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setSelectedRequest(null)}
                                    className="rounded-xl border border-[#e2e7df] px-3 py-1.5 text-xs text-[#5c685b] hover:bg-[#f4f6f2]"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={
                                        submitting ||
                                        modalMissingRequiredEvidence ||
                                        (reviewStatus === 'reviewed' &&
                                            resolutionAction !== 'manual_review' &&
                                            !identityAttested)
                                    }
                                    className="rounded-xl bg-[#2b5139] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#22442e] disabled:opacity-50"
                                >
                                    {submitting
                                        ? 'Submitting…'
                                        : reviewStatus === 'reviewed'
                                            ? 'Approve & Send 24h Link'
                                            : 'Confirm Decision'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
