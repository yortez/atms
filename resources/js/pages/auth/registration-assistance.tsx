import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    FileCheck2,
    Lock,
    RefreshCw,
    ShieldCheck,
    UploadCloud,
} from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { ApiError, apiRequest } from '@/lib/api';
import { login } from '@/routes';

type ProgramOption = {
    id: number;
    code: string;
    name: string;
};

type LookupResult = {
    tracking_code: string;
    name: string;
    masked_email: string;
    username?: string | null;
    program: string | null;
    graduation_year: number | null;
    status: 'pending' | 'reviewed' | 'needs_more_information' | 'rejected';
    claim_link_state?: 'active' | 'claimed' | 'expired' | null;
    claim_expires_at?: string | null;
    claimed_at?: string | null;
    has_selfie_uploaded?: boolean;
    review_note: string | null;
    created_at: string | null;
    reviewed_at: string | null;
};

type Props = {
    status?: string;
    reference?: string;
    programs?: ProgramOption[];
    lookupResult?: LookupResult | null;
    lookupError?: string | null;
};

const ID_DOCUMENT_OPTIONS = [
    { value: 'school_id', label: 'SEAIT Student / Alumni ID' },
    { value: 'diploma_tor', label: 'SEAIT Diploma or Official TOR' },
    { value: 'national_id', label: 'PhilSys National ID' },
    { value: 'drivers_license', label: "Driver's License (LTO)" },
    { value: 'passport', label: 'Philippine Passport' },
    { value: 'prc_id', label: 'PRC Professional License ID' },
    { value: 'other_gov_id', label: 'Other Valid Government ID (UMID, Postal, Voter)' },
] as const;

export default function RegistrationAssistance({
    status,
    reference,
    programs = [],
    lookupResult = null,
    lookupError = null,
}: Props) {
    const [activeMode, setActiveMode] = useState<'submit' | 'lookup'>(
        lookupResult || lookupError ? 'lookup' : 'submit',
    );

    // Precheck / Selfie requirement state
    const [selfieRequired, setSelfieRequired] = useState(false);
    const [selfieReason, setSelfieReason] = useState<string | null>(null);
    const [voluntarySelfie, setVoluntarySelfie] = useState(false);
    const [prechecking, setPrechecking] = useState(false);
    const [emailMismatchError, setEmailMismatchError] = useState<string | null>(null);

    const claimForm = useForm<{
        email: string;
        email_confirmation: string;
        last_name: string;
        first_name: string;
        middle_name: string;
        student_number: string;
        academic_program_id: string;
        graduation_year: string;
        date_of_birth: string;
        id_document_type: string;
        id_document: File | null;
        selfie_document: File | null;
        message: string;
    }>({
        email: '',
        email_confirmation: '',
        last_name: '',
        first_name: '',
        middle_name: '',
        student_number: '',
        academic_program_id: '',
        graduation_year: '',
        date_of_birth: '',
        id_document_type: 'school_id',
        id_document: null,
        selfie_document: null,
        message: '',
    });

    useEffect(() => {
        if (claimForm.errors.selfie_document) {
            setSelfieRequired(true);
            setSelfieReason(claimForm.errors.selfie_document);
        }
    }, [claimForm.errors.selfie_document]);

    // Status Checker state
    const [lookupReference, setLookupReference] = useState(() => {
        if (reference) return String(reference);
        if (lookupResult?.tracking_code) return lookupResult.tracking_code;
        if (typeof window !== 'undefined') {
            return new URLSearchParams(window.location.search).get('lookup_reference') ?? '';
        }
        return '';
    });
    const [lookupIdentifier, setLookupIdentifier] = useState(() => {
        if (typeof window !== 'undefined') {
            return new URLSearchParams(window.location.search).get('lookup_identifier') ?? '';
        }
        return '';
    });
    const [lookingUp, setLookingUp] = useState(false);

    // Status Checker follow-up OTP state (for Needs More Info upload OR Resend Expired Claim Link)
    const [lookupOtpSent, setLookupOtpSent] = useState(false);
    const [lookupOtpCode, setLookupOtpCode] = useState('');
    const [lookupOtpToken, setLookupOtpToken] = useState('');
    const [lookupOtpBusy, setLookupOtpBusy] = useState(false);
    const [lookupOtpError, setLookupOtpError] = useState<string | null>(null);

    const followUpForm = useForm<{
        tracking_code: string;
        email: string;
        email_verification_token: string;
        selfie_document: File | null;
        id_document: File | null;
        message: string;
    }>({
        tracking_code: lookupResult?.tracking_code ?? '',
        email: lookupIdentifier,
        email_verification_token: '',
        selfie_document: null,
        id_document: null,
        message: '',
    });

    const resendForm = useForm<{
        tracking_code: string;
        email: string;
        email_verification_token: string;
    }>({
        tracking_code: lookupResult?.tracking_code ?? '',
        email: lookupIdentifier,
        email_verification_token: '',
    });

    async function handleClaimSubmit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();

        const normalizedEmail = claimForm.data.email.trim().toLowerCase();
        const normalizedConfirm = claimForm.data.email_confirmation.trim().toLowerCase();
        if (normalizedEmail !== normalizedConfirm) {
            setEmailMismatchError(
                'Email addresses do not match. Please double-check to make sure you can receive your 24-hour activation link.',
            );
            return;
        }
        setEmailMismatchError(null);

        // Run lightweight precheck if selfie hasn't been attached yet so high-risk claims prompt cleanly
        if (!selfieRequired && !claimForm.data.selfie_document) {
            setPrechecking(true);
            try {
                const check = await apiRequest<{ requires_selfie: boolean; reason: string | null }>(
                    '/alumni/registration-assistance/precheck',
                    {
                        method: 'POST',
                        body: {
                            email: normalizedEmail,
                            last_name: claimForm.data.last_name,
                            first_name: claimForm.data.first_name,
                            middle_name: claimForm.data.middle_name || null,
                            student_number: claimForm.data.student_number || null,
                            academic_program_id: Number(claimForm.data.academic_program_id),
                            graduation_year: Number(claimForm.data.graduation_year),
                            date_of_birth: claimForm.data.date_of_birth,
                        },
                    },
                );
                if (check.requires_selfie) {
                    setSelfieRequired(true);
                    setSelfieReason(
                        check.reason ??
                            'Additional verification required: please attach a Selfie holding your Valid ID below.',
                    );
                    setPrechecking(false);
                    return;
                }
            } catch {
                // Fall through to normal server validation if fields were incomplete
            } finally {
                setPrechecking(false);
            }
        }

        claimForm.post('/alumni/registration-assistance', {
            forceFormData: true,
            preserveScroll: true,
        });
    }

    function handleLookupSubmit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        if (!lookupReference.trim() || !lookupIdentifier.trim()) return;
        setLookingUp(true);
        setLookupOtpSent(false);
        setLookupOtpCode('');
        setLookupOtpToken('');
        setLookupOtpError(null);
        router.get(
            '/alumni/registration-assistance',
            {
                lookup_reference: lookupReference.trim().toUpperCase(),
                lookup_identifier: lookupIdentifier.trim().toLowerCase(),
            },
            {
                preserveState: true,
                onFinish: () => setLookingUp(false),
            },
        );
    }

    async function handleSendLookupOtp() {
        const email = lookupIdentifier.trim();
        if (!email) {
            setLookupOtpError('Enter your request email address above first.');
            return;
        }
        setLookupOtpBusy(true);
        setLookupOtpError(null);
        try {
            await apiRequest('/alumni/registration-assistance/send-otp', {
                method: 'POST',
                body: { email, purpose: 'lookup_status' },
            });
            setLookupOtpSent(true);
        } catch (err) {
            setLookupOtpError(err instanceof ApiError ? err.message : 'Could not send OTP.');
        } finally {
            setLookupOtpBusy(false);
        }
    }

    async function handleVerifyLookupOtp() {
        const email = lookupIdentifier.trim();
        setLookupOtpBusy(true);
        setLookupOtpError(null);
        try {
            const res = await apiRequest<{ verified_token: string }>(
                '/alumni/registration-assistance/verify-otp',
                {
                    method: 'POST',
                    body: { email, code: lookupOtpCode.trim(), purpose: 'lookup_status' },
                },
            );
            setLookupOtpToken(res.verified_token);
            followUpForm.setData((prev) => ({
                ...prev,
                tracking_code: lookupResult?.tracking_code ?? lookupReference.trim(),
                email,
                email_verification_token: res.verified_token,
            }));
            resendForm.setData({
                tracking_code: lookupResult?.tracking_code ?? lookupReference.trim(),
                email,
                email_verification_token: res.verified_token,
            });
        } catch (err) {
            setLookupOtpError(err instanceof ApiError ? err.message : 'Invalid verification code.');
        } finally {
            setLookupOtpBusy(false);
        }
    }

    function handleFollowUpUpload(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        followUpForm.post('/alumni/registration-assistance/upload-evidence', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setLookupOtpToken('');
                setLookupOtpSent(false);
                setLookupOtpCode('');
            },
        });
    }

    function handleResendClaimLink(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        resendForm.post('/alumni/registration-assistance/resend-claim-link', {
            preserveScroll: true,
            onSuccess: () => {
                setLookupOtpToken('');
                setLookupOtpSent(false);
                setLookupOtpCode('');
            },
        });
    }

    function getStatusBadge(s: LookupResult['status']) {
        switch (s) {
            case 'reviewed':
                return {
                    label: 'Verified & Approved',
                    className: 'border-emerald-200 bg-emerald-50 text-emerald-900',
                };
            case 'needs_more_information':
                return {
                    label: 'Needs Additional Proof',
                    className: 'border-blue-200 bg-blue-50 text-blue-900',
                };
            case 'rejected':
                return {
                    label: 'Rejected',
                    className: 'border-red-200 bg-red-50 text-red-900',
                };
            default:
                return {
                    label: 'Pending Coordinator Verification',
                    className: 'border-amber-200 bg-amber-50 text-amber-900',
                };
        }
    }

    return (
        <>
            <Head title="Alumni registration assistance" />

            {/* Mode Switcher */}
            <div className="mb-5 grid grid-cols-2 gap-1.5 rounded-xl border border-zinc-200/80 bg-[#F5F4EE] p-1.5 dark:border-white/10 dark:bg-[#0A1006]">
                <button
                    type="button"
                    onClick={() => setActiveMode('submit')}
                    className={`flex h-10 items-center justify-center rounded-lg px-3 font-heading text-xs font-bold transition ${
                        activeMode === 'submit'
                            ? 'bg-[#001c17] text-white shadow-2xs dark:bg-[#E47818]'
                            : 'text-zinc-600 hover:bg-white/70 hover:text-zinc-900 dark:text-zinc-400 dark:hover:bg-white/5 dark:hover:text-white'
                    }`}
                >
                    Submit Claim Request
                </button>
                <button
                    type="button"
                    onClick={() => setActiveMode('lookup')}
                    className={`flex h-10 items-center justify-center rounded-lg px-3 font-heading text-xs font-bold transition ${
                        activeMode === 'lookup'
                            ? 'bg-[#001c17] text-white shadow-2xs dark:bg-[#E47818]'
                            : 'text-zinc-600 hover:bg-white/70 hover:text-zinc-900 dark:text-zinc-400 dark:hover:bg-white/5 dark:hover:text-white'
                    }`}
                >
                    Check Request Status
                </button>
            </div>

            {activeMode === 'lookup' ? (
                <div className="flex flex-col gap-5">
                    <p className="text-sm text-muted-foreground">
                        Enter your non-guessable Reference Code (e.g.{' '}
                        <code className="font-mono text-xs">CLM-2026-XXXXXXXX</code>) and the email
                        address used on your claim.
                    </p>

                    {status && (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-3.5 text-xs text-emerald-950">
                            {status}
                        </div>
                    )}

                    <form onSubmit={handleLookupSubmit} className="flex flex-col gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="lookup_reference">Reference code</Label>
                            <Input
                                id="lookup_reference"
                                value={lookupReference}
                                onChange={(e) => setLookupReference(e.target.value.toUpperCase())}
                                placeholder="e.g. CLM-2026-8F4K9P2M"
                                className="font-mono uppercase"
                                required
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="lookup_identifier">Email address</Label>
                            <Input
                                id="lookup_identifier"
                                type="email"
                                value={lookupIdentifier}
                                onChange={(e) => setLookupIdentifier(e.target.value)}
                                placeholder="email@example.com"
                                required
                            />
                        </div>
                        <Button type="submit" className="w-full" disabled={lookingUp}>
                            {lookingUp && <Spinner />}
                            Check status
                        </Button>
                    </form>

                    {lookupError && (
                        <div className="rounded-md border border-red-200 bg-red-50 p-3.5 text-xs text-red-900">
                            {lookupError}
                        </div>
                    )}

                    {lookupResult && (
                        <div className="space-y-3.5 rounded-xl border border-border bg-card p-4 text-sm shadow-xs">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="font-mono text-xs font-bold text-foreground">
                                    {lookupResult.tracking_code}
                                </span>
                                <span
                                    className={`rounded-full border px-2.5 py-0.5 text-xs font-semibold ${getStatusBadge(lookupResult.status).className}`}
                                >
                                    {getStatusBadge(lookupResult.status).label}
                                </span>
                            </div>

                            <div className="space-y-1 text-xs text-muted-foreground">
                                <p>
                                    Applicant:{' '}
                                    <span className="font-medium text-foreground">
                                        {lookupResult.name}
                                    </span>{' '}
                                    ({lookupResult.masked_email})
                                </p>
                                {lookupResult.program && (
                                    <p>
                                        Program:{' '}
                                        <span className="font-medium text-foreground">
                                            {lookupResult.program}
                                        </span>
                                        {lookupResult.graduation_year
                                            ? ` · Batch ${lookupResult.graduation_year}`
                                            : ''}
                                    </p>
                                )}
                            </div>

                            {lookupResult.status === 'reviewed' && (
                                <div className="space-y-2 rounded-lg border border-emerald-200 bg-emerald-50/80 p-3 text-xs text-emerald-950 dark:border-emerald-500/30 dark:bg-emerald-950/40 dark:text-emerald-200">
                                    <div className="flex items-center gap-1.5 font-semibold">
                                        <ShieldCheck className="size-4 text-emerald-700" />
                                        {lookupResult.claim_link_state === 'claimed'
                                            ? 'Account Activated'
                                            : lookupResult.claim_link_state === 'active'
                                                ? '24-Hour Set-Password Link Sent to Your Email'
                                                : '24-Hour Activation Link Expired'}
                                    </div>
                                    {lookupResult.username && (
                                        <p>
                                            Assigned Username:{' '}
                                            <code className="rounded bg-white/80 px-1.5 py-0.5 font-mono font-bold dark:bg-zinc-900">
                                                {lookupResult.username}
                                            </code>
                                        </p>
                                    )}
                                    <p className="leading-relaxed opacity-90">
                                        {lookupResult.claim_link_state === 'claimed'
                                            ? 'You have already set your private password and activated your SEAIT Alumni account.'
                                            : lookupResult.claim_link_state === 'active'
                                                ? `For your security, passwords are never shown on this page. Open the one-time activation link sent to ${lookupResult.masked_email} before ${lookupResult.claim_expires_at ? new Date(lookupResult.claim_expires_at).toLocaleString() : 'it expires'}.`
                                                : 'Your 24-hour activation link expired before it was used. Verify your email below to receive a fresh 24-hour link.'}
                                    </p>
                                </div>
                            )}

                            {lookupResult.review_note && (
                                <div className="rounded-md border border-border bg-muted/40 p-3 text-xs">
                                    <p className="font-semibold text-foreground">
                                        Reviewer Note:
                                    </p>
                                    <p className="mt-1 text-muted-foreground">
                                        {lookupResult.review_note}
                                    </p>
                                </div>
                            )}

                            {/* Resend Claim Link (if approved & not yet claimed) */}
                            {lookupResult.status === 'reviewed' &&
                                lookupResult.claim_link_state !== 'claimed' && (
                                    <div className="space-y-3 rounded-lg border border-border bg-muted/20 p-3 text-xs">
                                        <p className="font-semibold text-foreground">
                                            Need a fresh 24-hour Set-Password link?
                                        </p>
                                        {!lookupOtpToken ? (
                                            <div className="space-y-2">
                                                {!lookupOtpSent ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={lookupOtpBusy}
                                                        onClick={handleSendLookupOtp}
                                                        className="w-full text-xs"
                                                    >
                                                        {lookupOtpBusy ? (
                                                            <Spinner />
                                                        ) : (
                                                            <RefreshCw className="size-3.5" />
                                                        )}
                                                        Send 6-Digit Email Code to Resend Link
                                                    </Button>
                                                ) : (
                                                    <div className="flex gap-2">
                                                        <Input
                                                            value={lookupOtpCode}
                                                            onChange={(e) =>
                                                                setLookupOtpCode(e.target.value)
                                                            }
                                                            maxLength={6}
                                                            placeholder="6-digit code"
                                                            className="h-9 font-mono text-xs"
                                                        />
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            disabled={lookupOtpBusy}
                                                            onClick={handleVerifyLookupOtp}
                                                        >
                                                            Verify
                                                        </Button>
                                                    </div>
                                                )}
                                                {lookupOtpError && (
                                                    <p className="text-red-600">{lookupOtpError}</p>
                                                )}
                                            </div>
                                        ) : (
                                            <form onSubmit={handleResendClaimLink}>
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    disabled={resendForm.processing}
                                                    className="w-full bg-[#E47818] text-xs text-white hover:bg-[#F36C21]"
                                                >
                                                    {resendForm.processing && <Spinner />}
                                                    Email Fresh 24-Hour Activation Link Now
                                                </Button>
                                            </form>
                                        )}
                                    </div>
                                )}

                            {/* Additional Evidence Upload when status === 'needs_more_information' */}
                            {lookupResult.status === 'needs_more_information' && (
                                <div className="space-y-3 rounded-lg border border-blue-200 bg-blue-50/50 p-3.5 text-xs">
                                    <p className="font-semibold text-blue-950">
                                        Submit Additional Verification Proof (Selfie Holding Valid ID)
                                    </p>
                                    {!lookupOtpToken ? (
                                        <div className="space-y-2">
                                            <p className="text-blue-900/80">
                                                Confirm ownership of your email with a 6-digit code
                                                to securely upload your Selfie-with-ID.
                                            </p>
                                            {!lookupOtpSent ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={lookupOtpBusy}
                                                    onClick={handleSendLookupOtp}
                                                    className="w-full text-xs"
                                                >
                                                    {lookupOtpBusy && <Spinner />}
                                                    Send 6-Digit Verification Code
                                                </Button>
                                            ) : (
                                                <div className="flex gap-2">
                                                    <Input
                                                        value={lookupOtpCode}
                                                        onChange={(e) =>
                                                            setLookupOtpCode(e.target.value)
                                                        }
                                                        maxLength={6}
                                                        placeholder="Enter 6-digit OTP"
                                                        className="h-9 bg-white font-mono text-xs"
                                                    />
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        disabled={lookupOtpBusy}
                                                        onClick={handleVerifyLookupOtp}
                                                    >
                                                        Verify
                                                    </Button>
                                                </div>
                                            )}
                                            {lookupOtpError && (
                                                <p className="text-red-600">{lookupOtpError}</p>
                                            )}
                                        </div>
                                    ) : (
                                        <form
                                            onSubmit={handleFollowUpUpload}
                                            className="space-y-3"
                                        >
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="followup_selfie" className="text-xs">
                                                    Selfie Holding Valid ID (JPG/PNG/WEBP, max 5 MB)
                                                </Label>
                                                <Input
                                                    id="followup_selfie"
                                                    type="file"
                                                    accept=".jpg,.jpeg,.png,.webp"
                                                    required
                                                    onChange={(e) =>
                                                        followUpForm.setData(
                                                            'selfie_document',
                                                            e.target.files?.[0] ?? null,
                                                        )
                                                    }
                                                    className="bg-white text-xs"
                                                />
                                                <InputError
                                                    message={followUpForm.errors.selfie_document}
                                                />
                                            </div>
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="followup_id" className="text-xs">
                                                    Clearer Valid ID Photo (optional replacement)
                                                </Label>
                                                <Input
                                                    id="followup_id"
                                                    type="file"
                                                    accept=".jpg,.jpeg,.png,.webp,.pdf"
                                                    onChange={(e) =>
                                                        followUpForm.setData(
                                                            'id_document',
                                                            e.target.files?.[0] ?? null,
                                                        )
                                                    }
                                                    className="bg-white text-xs"
                                                />
                                                <InputError
                                                    message={followUpForm.errors.id_document}
                                                />
                                            </div>
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="followup_note" className="text-xs">
                                                    Clarification Note (optional)
                                                </Label>
                                                <Input
                                                    id="followup_note"
                                                    value={followUpForm.data.message}
                                                    onChange={(e) =>
                                                        followUpForm.setData(
                                                            'message',
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="e.g. Married surname on ID; maiden name on TOR"
                                                    className="bg-white text-xs"
                                                />
                                            </div>
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={followUpForm.processing}
                                                className="w-full bg-[#001c17] text-xs text-white"
                                            >
                                                {followUpForm.processing ? (
                                                    <Spinner />
                                                ) : (
                                                    <UploadCloud className="size-3.5" />
                                                )}
                                                Upload Verification & Return to Queue
                                            </Button>
                                        </form>
                                    )}
                                </div>
                            )}

                            {lookupResult.status === 'reviewed' &&
                                lookupResult.claim_link_state === 'claimed' && (
                                    <div className="pt-1">
                                        <Link
                                            href={login()}
                                            className="inline-flex w-full items-center justify-center rounded-md bg-primary px-4 py-2 text-xs font-semibold text-primary-foreground shadow-xs hover:opacity-90"
                                        >
                                            Proceed to Sign In
                                        </Link>
                                    </div>
                                )}
                        </div>
                    )}
                </div>
            ) : status && reference ? (
                <div
                    className="space-y-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950"
                    role="status"
                >
                    <div className="flex items-start gap-2.5">
                        <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-emerald-700" />
                        <div className="space-y-1">
                            <p className="font-medium">{status}</p>
                            <p className="text-xs text-emerald-900/80">
                                Save your private Reference Code below. Once approved, a one-time
                                24-hour Set-Password link will be sent directly to your email.
                            </p>
                        </div>
                    </div>
                    <div className="rounded-lg border border-emerald-300/70 bg-white px-3 py-2 font-mono text-sm font-bold tracking-wider text-emerald-950">
                        {reference}
                    </div>
                    <button
                        type="button"
                        onClick={() => {
                            setLookupReference(String(reference));
                            if (claimForm.data.email) {
                                setLookupIdentifier(claimForm.data.email);
                            }
                            setActiveMode('lookup');
                        }}
                        className="text-xs font-semibold text-emerald-900 underline underline-offset-4"
                    >
                        Track this request in the Status Checker →
                    </button>
                </div>
            ) : (
                <form onSubmit={handleClaimSubmit} className="flex flex-col gap-5">
                    <p className="text-sm text-muted-foreground">
                        Enter your official graduate details and attach a valid School or Government
                        photo ID so a coordinator can verify your record and email your 24-hour
                        activation link.
                    </p>

                    <fieldset disabled={claimForm.processing} className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="last_name">Last name</Label>
                                <Input
                                    id="last_name"
                                    required
                                    autoFocus
                                    value={claimForm.data.last_name}
                                    onChange={(e) => claimForm.setData('last_name', e.target.value)}
                                    autoComplete="family-name"
                                    placeholder="Dela Cruz"
                                />
                                <InputError message={claimForm.errors.last_name} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="first_name">First name</Label>
                                <Input
                                    id="first_name"
                                    required
                                    value={claimForm.data.first_name}
                                    onChange={(e) =>
                                        claimForm.setData('first_name', e.target.value)
                                    }
                                    autoComplete="given-name"
                                    placeholder="Clarisse"
                                />
                                <InputError message={claimForm.errors.first_name} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="middle_name">Middle name (optional)</Label>
                                <Input
                                    id="middle_name"
                                    value={claimForm.data.middle_name}
                                    onChange={(e) =>
                                        claimForm.setData('middle_name', e.target.value)
                                    }
                                    autoComplete="additional-name"
                                    placeholder="A."
                                />
                                <InputError message={claimForm.errors.middle_name} />
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="academic_program_id">Academic program</Label>
                                <select
                                    id="academic_program_id"
                                    required
                                    value={claimForm.data.academic_program_id}
                                    onChange={(e) =>
                                        claimForm.setData('academic_program_id', e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-sm text-foreground shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                >
                                    <option value="">Select academic program</option>
                                    {programs.map((program) => (
                                        <option key={program.id} value={program.id}>
                                            {program.code} — {program.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={claimForm.errors.academic_program_id} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="graduation_year">Batch / graduation year</Label>
                                <Input
                                    id="graduation_year"
                                    type="number"
                                    required
                                    min={1950}
                                    max={2100}
                                    value={claimForm.data.graduation_year}
                                    onChange={(e) =>
                                        claimForm.setData('graduation_year', e.target.value)
                                    }
                                    placeholder="e.g. 2024"
                                />
                                <InputError message={claimForm.errors.graduation_year} />
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="date_of_birth">Date of birth</Label>
                                <Input
                                    id="date_of_birth"
                                    type="date"
                                    required
                                    value={claimForm.data.date_of_birth}
                                    onChange={(e) =>
                                        claimForm.setData('date_of_birth', e.target.value)
                                    }
                                    autoComplete="bday"
                                />
                                <InputError message={claimForm.errors.date_of_birth} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="student_number">
                                    Student number (optional if forgotten)
                                </Label>
                                <Input
                                    id="student_number"
                                    value={claimForm.data.student_number}
                                    onChange={(e) =>
                                        claimForm.setData(
                                            'student_number',
                                            e.target.value.toUpperCase(),
                                        )
                                    }
                                    placeholder="e.g. 2020-00123"
                                    className="font-mono uppercase"
                                />
                                <InputError message={claimForm.errors.student_number} />
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="email">Active email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    required
                                    value={claimForm.data.email}
                                    onChange={(e) => {
                                        claimForm.setData('email', e.target.value);
                                        setEmailMismatchError(null);
                                    }}
                                    autoComplete="email"
                                    placeholder="email@example.com"
                                />
                                <InputError message={claimForm.errors.email} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="email_confirmation">Confirm email address</Label>
                                <Input
                                    id="email_confirmation"
                                    type="email"
                                    required
                                    value={claimForm.data.email_confirmation}
                                    onChange={(e) => {
                                        claimForm.setData('email_confirmation', e.target.value);
                                        setEmailMismatchError(null);
                                    }}
                                    autoComplete="email"
                                    placeholder="Re-enter email@example.com"
                                />
                                <InputError
                                    message={
                                        emailMismatchError ?? claimForm.errors.email_confirmation
                                    }
                                />
                            </div>
                        </div>

                        {/* Proof of Identity Section */}
                        <div className="space-y-3 rounded-xl border border-zinc-200 bg-zinc-50/70 p-3.5 dark:border-white/10 dark:bg-white/5">
                            <div className="flex items-center gap-1.5 text-xs font-bold text-foreground">
                                <FileCheck2 className="size-4 text-[#E47818]" />
                                Proof of Identity (Required)
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="id_document_type" className="text-xs">
                                        Document Type
                                    </Label>
                                    <select
                                        id="id_document_type"
                                        required
                                        value={claimForm.data.id_document_type}
                                        onChange={(e) =>
                                            claimForm.setData('id_document_type', e.target.value)
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground shadow-xs outline-none"
                                    >
                                        {ID_DOCUMENT_OPTIONS.map((opt) => (
                                            <option key={opt.value} value={opt.value}>
                                                {opt.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={claimForm.errors.id_document_type} />
                                </div>

                                <div className="grid gap-1.5">
                                    <Label htmlFor="id_document" className="text-xs">
                                        Upload Valid ID / Proof (JPG, PNG, WEBP, PDF · max 5 MB)
                                    </Label>
                                    <Input
                                        id="id_document"
                                        type="file"
                                        required
                                        accept=".jpg,.jpeg,.png,.webp,.pdf"
                                        onChange={(e) =>
                                            claimForm.setData(
                                                'id_document',
                                                e.target.files?.[0] ?? null,
                                            )
                                        }
                                        className="bg-white text-xs dark:bg-zinc-900"
                                    />
                                    <InputError message={claimForm.errors.id_document} />
                                </div>
                            </div>

                            {selfieRequired ? (
                                <div className="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950">
                                    <div className="flex items-start gap-2">
                                        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-700" />
                                        <div className="space-y-1">
                                            <p className="font-semibold">
                                                High-Assurance Check: Selfie Holding Valid ID Required
                                            </p>
                                            <p className="leading-relaxed opacity-90">
                                                {selfieReason}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="grid gap-1.5 pt-1">
                                        <Label
                                            htmlFor="selfie_document"
                                            className="text-xs font-semibold text-amber-950"
                                        >
                                            Attach Selfie Holding Your Valid ID (JPG, PNG, WEBP · max
                                            5 MB)
                                        </Label>
                                        <Input
                                            id="selfie_document"
                                            type="file"
                                            required
                                            accept=".jpg,.jpeg,.png,.webp"
                                            onChange={(e) =>
                                                claimForm.setData(
                                                    'selfie_document',
                                                    e.target.files?.[0] ?? null,
                                                )
                                            }
                                            className="bg-white text-xs"
                                        />
                                        <InputError message={claimForm.errors.selfie_document} />
                                    </div>
                                </div>
                            ) : (
                                <div className="space-y-2">
                                    <button
                                        type="button"
                                        onClick={() => setVoluntarySelfie((v) => !v)}
                                        className="text-[11px] font-medium text-[#E47818] hover:underline"
                                    >
                                        {voluntarySelfie
                                            ? 'Hide optional Selfie-with-ID upload'
                                            : '+ Married surname or changed details? Attach a Selfie holding your ID now for faster approval'}
                                    </button>
                                    {voluntarySelfie && (
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="selfie_document_opt" className="text-xs">
                                                Selfie Holding Valid ID (optional · JPG/PNG/WEBP)
                                            </Label>
                                            <Input
                                                id="selfie_document_opt"
                                                type="file"
                                                accept=".jpg,.jpeg,.png,.webp"
                                                onChange={(e) =>
                                                    claimForm.setData(
                                                        'selfie_document',
                                                        e.target.files?.[0] ?? null,
                                                    )
                                                }
                                                className="bg-white text-xs dark:bg-zinc-900"
                                            />
                                            <InputError
                                                message={claimForm.errors.selfie_document}
                                            />
                                        </div>
                                    )}
                                </div>
                            )}

                            <p className="flex items-start gap-1.5 text-[11px] leading-relaxed text-muted-foreground">
                                <Lock className="mt-0.5 size-3.5 shrink-0 text-emerald-700" />
                                <span>
                                    <strong>RA 10173 Data Privacy Notice:</strong> Uploaded ID
                                    verification files are stored privately, restricted strictly to
                                    authorized SEAIT verifiers, and automatically purged 30 days
                                    after claim resolution.
                                </span>
                            </p>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="message">
                                Additional notes for Registrar / Coordinator (optional)
                            </Label>
                            <textarea
                                id="message"
                                maxLength={1000}
                                rows={2}
                                value={claimForm.data.message}
                                onChange={(e) => claimForm.setData('message', e.target.value)}
                                placeholder="e.g. Maiden name on graduation masterlist was Santos."
                                className="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                            <InputError message={claimForm.errors.message} />
                        </div>

                        <Button
                            type="submit"
                            disabled={claimForm.processing || prechecking}
                            className="h-11 w-full rounded-xl bg-[#E47818] font-heading text-xs font-bold text-white shadow-md transition hover:bg-[#F36C21] sm:text-sm"
                        >
                            {(claimForm.processing || prechecking) && <Spinner />}
                            {selfieRequired
                                ? 'Submit High-Assurance Verification Claim'
                                : 'Submit Record Claim Request'}
                        </Button>
                    </fieldset>
                </form>
            )}

            <div className="mt-6 flex flex-col items-center justify-between gap-2 border-t border-zinc-200/80 pt-4 text-xs text-zinc-600 sm:flex-row dark:border-white/10 dark:text-zinc-400">
                <Link
                    href={login()}
                    className="font-heading font-bold text-[#E47818] underline-offset-4 hover:underline"
                >
                    ← Return to Sign In
                </Link>
                <span className="text-[11px] text-zinc-500">
                    Already know your username & password? Sign in directly.
                </span>
            </div>
        </>
    );
}

RegistrationAssistance.layout = {
    title: 'Registrar Claim Assistance',
    description:
        'Submit valid photo identification for SEAIT Registrar / Coordinator verification to receive a secure 24-hour account activation link',
};
