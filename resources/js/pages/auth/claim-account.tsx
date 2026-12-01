import { Form, Head, Link } from '@inertiajs/react';
import { AlertCircle, CheckCircle2, Lock, ShieldCheck } from 'lucide-react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';

type Props = {
    valid: boolean;
    invalidReason?: 'invalid' | 'already_claimed' | 'expired' | null;
    trackingCode: string;
    token?: string | null;
    recipientName?: string | null;
    username?: string | null;
    email?: string | null;
    expiresAt?: string | null;
};

export default function ClaimAccount({
    valid,
    invalidReason,
    trackingCode,
    token,
    recipientName,
    username,
    email,
    expiresAt,
}: Props) {
    return (
        <>
            <Head title="Activate your alumni account" />

            {!valid ? (
                <div className="space-y-4">
                    <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-500/30 dark:bg-amber-950/40 dark:text-amber-200">
                        <div className="flex items-start gap-2.5">
                            <AlertCircle className="mt-0.5 size-4 shrink-0 text-amber-700 dark:text-amber-400" />
                            <div className="space-y-1">
                                <p className="font-semibold">
                                    {invalidReason === 'already_claimed'
                                        ? 'This account has already been activated'
                                        : invalidReason === 'expired'
                                            ? 'This 24-hour activation link has expired'
                                            : 'Invalid or unavailable activation link'}
                                </p>
                                <p className="text-xs leading-relaxed opacity-90">
                                    {invalidReason === 'already_claimed'
                                        ? 'You have already used this one-time activation link to set your password. You can sign in directly below.'
                                        : invalidReason === 'expired'
                                            ? `Reference ${trackingCode} expired after 24 hours for your security. Open the Status Checker and verify your email with a 6-digit code to receive a fresh activation link.`
                                            : 'Please verify that you opened the complete link from your approved SEAIT email notification, or check your request in the Status Checker.'}
                                </p>
                            </div>
                        </div>
                    </div>

                    <div className="grid gap-2 sm:grid-cols-2">
                        <Link
                            href={`/alumni/registration-assistance?lookup_reference=${encodeURIComponent(trackingCode)}`}
                            className="inline-flex h-10 items-center justify-center rounded-xl border border-input bg-background px-4 text-xs font-semibold text-foreground hover:bg-muted"
                        >
                            Open Status Checker
                        </Link>
                        <Link
                            href={login()}
                            className="inline-flex h-10 items-center justify-center rounded-xl bg-[#E47818] px-4 text-xs font-bold text-white hover:bg-[#F36C21]"
                        >
                            Proceed to Sign In
                        </Link>
                    </div>
                </div>
            ) : (
                <Form
                    action={`/alumni/claim-account/${encodeURIComponent(trackingCode)}`}
                    method="post"
                    transform={(data) => ({ ...data, token })}
                    resetOnSuccess={['password', 'password_confirmation']}
                    disableWhileProcessing
                    className="flex flex-col gap-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="space-y-2 rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 text-xs text-emerald-950 dark:border-emerald-500/30 dark:bg-emerald-950/30 dark:text-emerald-200">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="inline-flex items-center gap-1.5 font-semibold">
                                        <ShieldCheck className="size-4 text-emerald-700 dark:text-emerald-400" />
                                        Verified Graduate Account
                                    </span>
                                    <span className="font-mono text-[11px] opacity-80">
                                        {trackingCode}
                                    </span>
                                </div>
                                {recipientName && (
                                    <p>
                                        Graduate: <span className="font-semibold">{recipientName}</span>
                                    </p>
                                )}
                                <div className="grid gap-2 pt-1 sm:grid-cols-2">
                                    {username && (
                                        <div className="rounded-lg bg-white/85 px-2.5 py-1.5 dark:bg-zinc-900/60">
                                            <span className="block text-[10px] font-semibold tracking-wider text-emerald-800/80 uppercase dark:text-emerald-300/80">
                                                Portal Username
                                            </span>
                                            <code className="font-mono text-xs font-bold">{username}</code>
                                        </div>
                                    )}
                                    {email && (
                                        <div className="rounded-lg bg-white/85 px-2.5 py-1.5 dark:bg-zinc-900/60">
                                            <span className="block text-[10px] font-semibold tracking-wider text-emerald-800/80 uppercase dark:text-emerald-300/80">
                                                Verified Login Email
                                            </span>
                                            <span className="truncate font-mono text-xs font-semibold">{email}</span>
                                        </div>
                                    )}
                                </div>
                                {expiresAt && (
                                    <p className="text-[11px] opacity-80">
                                        One-time link valid until {new Date(expiresAt).toLocaleString()}.
                                    </p>
                                )}
                            </div>

                            <InputError message={errors.token} />

                            <div className="grid gap-2">
                                <Label htmlFor="date_of_birth">
                                    Confirm your Date of Birth
                                </Label>
                                <Input
                                    id="date_of_birth"
                                    name="date_of_birth"
                                    type="date"
                                    required
                                    autoComplete="bday"
                                />
                                <p className="text-[11px] text-muted-foreground">
                                    Identity safeguard: must match your verified Registrar birthdate.
                                </p>
                                <InputError message={errors.date_of_birth} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password">Create New Password</Label>
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    required
                                    autoFocus
                                    autoComplete="new-password"
                                    placeholder="Enter a strong private password"
                                />
                                <InputError message={errors.password} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password_confirmation">
                                    Confirm New Password
                                </Label>
                                <PasswordInput
                                    id="password_confirmation"
                                    name="password_confirmation"
                                    required
                                    autoComplete="new-password"
                                    placeholder="Re-enter your new password"
                                />
                                <InputError message={errors.password_confirmation} />
                            </div>

                            <Button
                                type="submit"
                                disabled={processing}
                                className="h-11 w-full rounded-xl bg-[#E47818] font-heading text-xs font-bold text-white shadow-md transition hover:bg-[#F36C21] sm:text-sm"
                            >
                                {processing ? <Spinner /> : <Lock className="size-4" />}
                                Activate Account & Save Password
                            </Button>

                            <p className="flex items-center justify-center gap-1.5 text-center text-[11px] text-muted-foreground">
                                <CheckCircle2 className="size-3.5 text-emerald-600" />
                                Zero-plaintext security: SEAIT staff never see your password.
                            </p>
                        </>
                    )}
                </Form>
            )}
        </>
    );
}

ClaimAccount.layout = {
    title: 'Activate SEAIT Alumni Account',
    description:
        'Confirm your birthdate and set your private portal password using your one-time 24-hour claim link',
};

