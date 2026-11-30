<x-layouts.guest title="Account Security - WapApp">
    <main class="flex min-h-screen items-center justify-center p-4 sm:p-8">
        <div class="w-full max-w-[640px] rounded-2xl bg-elevated p-5 sm:rounded-[24px] sm:p-8 md:p-12">
            <x-auth.two-factor-logo />

            <header class="mt-8 flex flex-col gap-3 sm:mt-12 sm:gap-4">
                <h1 class="text-2xl font-bold leading-[1.2] text-text-primary sm:text-[32px]">Account security</h1>
                <p class="text-sm font-medium leading-[1.5] text-text-primary/54 sm:text-base">Protect your account with two-factor authentication (TOTP).</p>
            </header>

            @if (session('status'))
                <div class="mt-6 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-600 sm:mt-8">
                    {{ session('status') }}
                </div>
            @endif

            @if ($enabled)
                <div class="mt-6 rounded-xl border border-green-200 bg-green-50 p-4 text-sm font-medium text-green-700 sm:mt-8">
                    Two-factor authentication is enabled on your account.
                </div>

                <form
                    action="{{ route('account.security.disable') }}"
                    method="POST"
                    class="mt-6 sm:mt-8"
                    data-confirm="Disable two-factor authentication on your account?"
                    data-confirm-title="Disable 2FA"
                    data-confirm-label="Disable 2FA"
                    data-confirm-variant="danger"
                >
                    @csrf
                    @method('DELETE')
                    <x-ui.button type="submit" class="w-full rounded-xl p-3.5 sm:w-auto">Disable 2FA</x-ui.button>
                </form>
            @else
                <div class="mt-6 flex flex-col gap-5 sm:mt-8 sm:gap-6">
                    <p class="text-sm font-medium text-text-muted">Scan this QR code with Google Authenticator, Authy, or any TOTP app.</p>

                    <div class="mx-auto flex w-full max-w-[260px] justify-center overflow-hidden rounded-xl border border-border bg-white p-3 sm:max-w-[280px] sm:p-4 [&_svg]:h-auto [&_svg]:w-full">
                        {!! $qrCode !!}
                    </div>

                    <p class="break-all text-sm font-medium text-text-muted">
                        Manual setup key:
                        <span class="mt-1 block font-mono text-text-primary sm:mt-0 sm:inline">{{ $secret }}</span>
                    </p>

                    <form action="{{ route('account.security.enable') }}" method="POST" class="flex flex-col gap-5 sm:gap-6">
                        @csrf
                        <input type="hidden" name="secret" value="{{ $secret }}">

                        <x-auth.otp-inputs
                            name="code"
                            label="Confirm with 6-digit code"
                            :error="$errors->first('code')"
                            :old="old('code')"
                        />

                        <x-ui.button type="submit" class="w-full rounded-xl p-3.5">Enable 2FA</x-ui.button>
                    </form>
                </div>
            @endif

            @if (! empty($recoveryCodes))
                <div class="mt-6 rounded-xl border border-border bg-muted-surface p-4 sm:mt-8">
                    <p class="mb-3 text-sm font-semibold text-text-primary">Save these recovery codes</p>
                    <ul class="grid grid-cols-1 gap-2 font-mono text-xs sm:grid-cols-2 sm:text-sm">
                        @foreach ($recoveryCodes as $code)
                            <li class="break-all rounded-lg bg-elevated px-2 py-1.5">{{ $code }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </main>
</x-layouts.guest>
