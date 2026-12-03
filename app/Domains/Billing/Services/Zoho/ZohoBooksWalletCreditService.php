<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services\Zoho;

use App\Models\BillingAddress;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Zoho Books integration for wallet top-ups (legacy Razorpay → paid invoice parity).
 */
class ZohoBooksWalletCreditService
{
    public function isConfigured(): bool
    {
        return filled(config('services.zoho.invoice_refresh_token'))
            && filled(config('services.zoho.client_id'))
            && filled(config('services.zoho.client_secret'))
            && filled(config('services.zoho.organization_id'));
    }

    /**
     * Create a Zoho Books invoice and record the Razorpay payment as paid.
     *
     * @return array{invoice_id: string, invoice_number: ?string, invoice_url: ?string, contact_id: string}
     */
    public function createPaidWalletCreditInvoice(
        Tenant $tenant,
        User $user,
        float $amount,
        string $referenceNumber,
        string $paymentReference,
        ?BillingAddress $billingAddress = null,
        ?string $paymentMode = null,
    ): array {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Zoho Books is not configured.');
        }

        $accessToken = $this->refreshAccessToken();
        $contactId = $this->resolveOrCreateContactId($accessToken, $tenant, $user, $billingAddress);
        $amount = round($amount, 2);

        $line = $this->buildLineItem($amount);
        $line['description'] = 'WAPAPP Wallet Credits Top-up (Razorpay)';

        $orgId = $this->organizationId();
        $payload = [
            'customer_id' => $contactId,
            'reference_number' => $referenceNumber,
            'date' => now()->format('Y-m-d'),
            'due_date' => now()->format('Y-m-d'),
            'line_items' => [$line],
        ];

        $currencyId = config('services.zoho.wallet_invoice_currency_id');
        if (filled($currencyId)) {
            $payload['currency_id'] = $currencyId;
        }

        $url = $this->booksBaseUrl().'/invoices?organization_id='.rawurlencode($orgId);
        $response = Http::withHeaders($this->orgHeaders($accessToken))->timeout(60)->post($url, $payload);

        if (! $response->successful()) {
            $body = $response->json();
            $message = is_array($body) ? ($body['message'] ?? json_encode($body)) : $response->body();
            throw new RuntimeException('Zoho invoice create failed: '.$message);
        }

        $invoice = $response->json()['invoice'] ?? null;
        if (! is_array($invoice) || empty($invoice['invoice_id'])) {
            throw new RuntimeException('Zoho invoice create returned no invoice_id.');
        }

        $this->assertInvoiceAmount($invoice, $amount);

        $zohoInvoiceId = (string) $invoice['invoice_id'];
        $invoiceNumber = isset($invoice['invoice_number']) ? (string) $invoice['invoice_number'] : null;
        $invoiceTotal = (float) ($invoice['total'] ?? $amount);

        $this->markInvoiceAsSent($accessToken, $zohoInvoiceId);
        $this->recordCustomerPayment(
            $accessToken,
            $contactId,
            $zohoInvoiceId,
            $invoiceTotal,
            $invoiceNumber ?? $zohoInvoiceId,
            $paymentReference,
            $paymentMode ?? (string) config('services.zoho.wallet_razorpay_payment_mode', 'razorpay'),
        );

        $latestInvoice = $this->fetchInvoice($accessToken, $zohoInvoiceId);

        return [
            'invoice_id' => $zohoInvoiceId,
            'invoice_number' => $invoiceNumber,
            'invoice_url' => $this->extractInvoiceUrl($latestInvoice),
            'contact_id' => $contactId,
        ];
    }

    public function refreshAccessToken(): string
    {
        $refreshToken = config('services.zoho.invoice_refresh_token');
        $clientId = config('services.zoho.client_id');
        $clientSecret = config('services.zoho.client_secret');

        if (! $refreshToken || ! $clientId || ! $clientSecret) {
            throw new RuntimeException('Zoho OAuth credentials are not configured.');
        }

        $accountsHost = rtrim((string) config('services.zoho.accounts_host', 'https://accounts.zoho.com'), '/');
        $response = Http::asForm()->timeout(45)->post($accountsHost.'/oauth/v2/token', [
            'refresh_token' => $refreshToken,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'grant_type' => 'refresh_token',
        ]);

        $data = $response->json();
        if (! $response->successful() || empty($data['access_token'])) {
            $msg = $data['error_description'] ?? $data['error'] ?? $response->body();
            throw new RuntimeException('Zoho token request failed: '.$msg);
        }

        return (string) $data['access_token'];
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchInvoice(string $accessToken, string $zohoInvoiceId): array
    {
        $orgId = $this->organizationId();
        $url = $this->booksBaseUrl().'/invoices/'.rawurlencode($zohoInvoiceId).'?organization_id='.rawurlencode($orgId);
        $response = Http::withHeaders($this->orgHeaders($accessToken))->timeout(45)->get($url);
        if (! $response->successful()) {
            throw new RuntimeException('Zoho invoice fetch failed: HTTP '.$response->status());
        }
        $json = $response->json();
        if (empty($json['invoice']) || ! is_array($json['invoice'])) {
            throw new RuntimeException('Zoho invoice response missing invoice object.');
        }

        return $json['invoice'];
    }

    public function recordCustomerPayment(
        string $accessToken,
        string $contactId,
        string $zohoInvoiceId,
        float $amount,
        string $invoiceNumber,
        string $paymentReference,
        string $paymentMode,
    ): void {
        $orgId = $this->organizationId();
        $payload = [
            'customer_id' => $contactId,
            'payment_mode' => $paymentMode,
            'amount' => round($amount, 2),
            'date' => now()->toDateString(),
            'reference_number' => $paymentReference,
            'description' => 'Razorpay wallet top-up - '.$invoiceNumber,
            'invoices' => [
                [
                    'invoice_id' => $zohoInvoiceId,
                    'amount_applied' => round($amount, 2),
                ],
            ],
            'bank_charges' => 0,
        ];

        $url = $this->booksBaseUrl().'/customerpayments?organization_id='.rawurlencode($orgId);
        $response = Http::withHeaders($this->orgHeaders($accessToken))->timeout(60)->post($url, $payload);

        if (! $response->successful()) {
            $body = $response->json();
            $message = is_array($body) ? ($body['message'] ?? json_encode($body)) : $response->body();
            throw new RuntimeException('Zoho customer payment failed: '.$message);
        }
    }

    private function booksBaseUrl(): string
    {
        return rtrim((string) config('services.zoho.books_api_base', 'https://www.zohoapis.com/books/v3'), '/');
    }

    private function organizationId(): string
    {
        $id = (string) config('services.zoho.organization_id', '');
        if ($id === '') {
            throw new RuntimeException('Zoho organization id is not configured.');
        }

        return $id;
    }

    /**
     * @return array<string, string>
     */
    private function orgHeaders(string $accessToken): array
    {
        return [
            'Authorization' => 'Zoho-oauthtoken '.$accessToken,
            'X-com-zoho-invoice-organizationid' => $this->organizationId(),
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLineItem(float $amount): array
    {
        $line = [
            'name' => (string) config('services.zoho.wallet_line_name', 'WAPAPP Wallet Credits'),
            'description' => 'WAPAPP Wallet Credits Top-up',
            'rate' => round($amount, 4),
            'quantity' => 1,
            'item_total' => round($amount, 4),
        ];

        $taxId = config('services.zoho.wallet_line_tax_id');
        if (filled($taxId)) {
            $line['tax_id'] = $taxId;
        }

        return $line;
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function assertInvoiceAmount(array $invoice, float $expectedAmount): void
    {
        $lineItems = $invoice['line_items'] ?? [];
        $rate = 0.0;
        if (is_array($lineItems) && isset($lineItems[0]) && is_array($lineItems[0])) {
            $rate = (float) ($lineItems[0]['rate'] ?? 0);
        }
        $total = (float) ($invoice['total'] ?? 0);

        if ($rate <= 0 || $total <= 0) {
            throw new RuntimeException('Zoho invoice amount is zero. Please verify line item and tax configuration.');
        }

        if (abs($rate - $expectedAmount) >= 0.009) {
            throw new RuntimeException('Zoho invoice amount mismatch. Expected '.$expectedAmount.', got '.$rate);
        }
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function extractInvoiceUrl(array $invoice): ?string
    {
        foreach (['invoice_url', 'url', 'permalink'] as $key) {
            if (! empty($invoice[$key]) && is_string($invoice[$key])) {
                return $invoice[$key];
            }
        }

        return null;
    }

    private function markInvoiceAsSent(string $accessToken, string $zohoInvoiceId): void
    {
        $orgId = $this->organizationId();
        $url = $this->booksBaseUrl().'/invoices/'.rawurlencode($zohoInvoiceId).'/status/sent?organization_id='.rawurlencode($orgId);
        $response = Http::withHeaders($this->orgHeaders($accessToken))->timeout(45)->post($url);

        if (! $response->successful()) {
            $body = $response->json();
            $message = is_array($body) ? ($body['message'] ?? json_encode($body)) : $response->body();
            throw new RuntimeException('Zoho invoice mark sent failed: '.$message);
        }
    }

    private function resolveOrCreateContactId(
        string $accessToken,
        Tenant $tenant,
        User $user,
        ?BillingAddress $billingAddress,
    ): string {
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $cached = trim((string) ($settings['zoho_books_contact_id'] ?? ''));
        if ($cached !== '') {
            return $cached;
        }

        $email = strtolower(trim((string) ($user->email ?: $tenant->email ?: '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException(
                'Unable to create Zoho Books contact: account email is missing or invalid. Update the customer email and retry.'
            );
        }

        $contactName = $this->resolveContactName($tenant, $user, $billingAddress);

        // Prefer email match; Zoho contacts often keep a different email than the app user,
        // so also match by contact/company name before creating.
        $found = $this->searchContactIdByEmail($accessToken, $email)
            ?? $this->searchContactIdByName($accessToken, $contactName);
        if ($found) {
            $this->persistTenantZohoContact($tenant, $found);

            return $found;
        }

        try {
            $created = $this->createContactInZohoBooks(
                $accessToken,
                $tenant,
                $user,
                $billingAddress,
                $email,
                $contactName,
            );
        } catch (RuntimeException $exception) {
            // Duplicate name/email: reuse the existing Zoho customer instead of failing the invoice.
            if ($this->isDuplicateContactError($exception->getMessage())) {
                $existing = $this->searchContactIdByEmail($accessToken, $email)
                    ?? $this->searchContactIdByName($accessToken, $contactName)
                    ?? $this->searchContactIdFromDuplicateMessage($accessToken, $exception->getMessage());
                if ($existing) {
                    $this->persistTenantZohoContact($tenant, $existing);

                    return $existing;
                }
            }

            throw $exception;
        }

        $this->persistTenantZohoContact($tenant, $created);

        return $created;
    }

    private function resolveContactName(Tenant $tenant, User $user, ?BillingAddress $billingAddress): string
    {
        $name = trim((string) (
            $billingAddress?->company_name
            ?: $tenant->company_name
            ?: $user->name
            ?: $tenant->name
            ?: 'WapApp Customer'
        ));

        return $name !== '' ? $name : 'WapApp Customer';
    }

    private function persistTenantZohoContact(Tenant $tenant, string $contactId): void
    {
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        if (($settings['zoho_books_contact_id'] ?? null) === $contactId) {
            return;
        }

        $settings['zoho_books_contact_id'] = $contactId;
        $tenant->forceFill(['settings' => $settings])->save();
    }

    private function searchContactIdByEmail(string $accessToken, string $email): ?string
    {
        $orgId = $this->organizationId();
        $needle = strtolower(trim($email));

        // Prefer primary-contact email filter; then contains; then free-text.
        $queries = [
            ['url' => $this->booksBaseUrl().'/contacts?organization_id='.rawurlencode($orgId)
                .'&contact_type=customer&email='.rawurlencode($email), 'exact' => false],
            ['url' => $this->booksBaseUrl().'/contacts?organization_id='.rawurlencode($orgId)
                .'&contact_type=customer&email_contains='.rawurlencode($email), 'exact' => true],
            ['url' => $this->booksBaseUrl().'/contacts?organization_id='.rawurlencode($orgId)
                .'&search_text='.rawurlencode($email), 'exact' => true],
        ];

        foreach ($queries as $query) {
            $response = Http::withHeaders($this->orgHeaders($accessToken))->timeout(45)->get($query['url']);
            if (! $response->successful()) {
                Log::warning('Zoho Books contact search failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                continue;
            }

            $contacts = $response->json()['contacts'] ?? [];
            if (! is_array($contacts) || $contacts === []) {
                continue;
            }

            foreach ($contacts as $row) {
                if (! is_array($row) || empty($row['contact_id'])) {
                    continue;
                }

                if (! $query['exact']) {
                    return (string) $row['contact_id'];
                }

                $rowEmail = strtolower(trim((string) ($row['email'] ?? '')));
                if ($rowEmail === $needle) {
                    return (string) $row['contact_id'];
                }
            }
        }

        return null;
    }

    private function searchContactIdByName(string $accessToken, string $name): ?string
    {
        $name = trim($name);
        if ($name === '' || strcasecmp($name, 'WapApp Customer') === 0) {
            return null;
        }

        $orgId = $this->organizationId();
        $needle = strtolower($name);

        $queries = [
            $this->booksBaseUrl().'/contacts?organization_id='.rawurlencode($orgId)
                .'&contact_type=customer&contact_name='.rawurlencode($name),
            $this->booksBaseUrl().'/contacts?organization_id='.rawurlencode($orgId)
                .'&contact_type=customer&company_name='.rawurlencode($name),
            $this->booksBaseUrl().'/contacts?organization_id='.rawurlencode($orgId)
                .'&search_text='.rawurlencode($name),
        ];

        foreach ($queries as $url) {
            $response = Http::withHeaders($this->orgHeaders($accessToken))->timeout(45)->get($url);
            if (! $response->successful()) {
                Log::warning('Zoho Books contact name search failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                continue;
            }

            $contacts = $response->json()['contacts'] ?? [];
            if (! is_array($contacts) || $contacts === []) {
                continue;
            }

            foreach ($contacts as $row) {
                if (! is_array($row) || empty($row['contact_id'])) {
                    continue;
                }

                $rowName = strtolower(trim((string) ($row['contact_name'] ?? '')));
                $rowCompany = strtolower(trim((string) ($row['company_name'] ?? '')));
                if ($rowName === $needle || $rowCompany === $needle) {
                    return (string) $row['contact_id'];
                }
            }
        }

        return null;
    }

    /**
     * Parse Zoho's "The customer \"NAME\" already exists" and look that name up.
     */
    private function searchContactIdFromDuplicateMessage(string $accessToken, string $message): ?string
    {
        if (! preg_match('/customer\s+"([^"]+)"\s+already exists/i', $message, $matches)) {
            return null;
        }

        $name = trim((string) ($matches[1] ?? ''));
        if ($name === '') {
            return null;
        }

        return $this->searchContactIdByName($accessToken, $name);
    }

    private function createContactInZohoBooks(
        string $accessToken,
        Tenant $tenant,
        User $user,
        ?BillingAddress $billingAddress,
        string $email,
        ?string $contactName = null,
    ): string {
        $name = trim((string) ($contactName ?: $this->resolveContactName($tenant, $user, $billingAddress)));
        $phone = trim((string) ($user->phone ?? $tenant->phone ?? $billingAddress?->phone ?? ''));
        $parts = preg_split('/\s+/', $name !== '' ? $name : 'WapApp Customer', 2) ?: ['WapApp', 'Customer'];

        // Email belongs on the primary contact person only. Sending the same email
        // on both contact + contact_persons is rejected by newer Zoho Books orgs.
        $contactData = [
            'contact_name' => $name !== '' ? $name : 'WapApp Customer',
            'contact_type' => 'customer',
            'company_name' => (string) ($billingAddress?->company_name ?: $tenant->company_name ?: $name),
            'phone' => $phone,
            'mobile' => $phone,
            'contact_persons' => [[
                'first_name' => $parts[0] ?? 'WapApp',
                'last_name' => $parts[1] ?? 'Customer',
                'email' => $email,
                'mobile' => $phone,
                'is_primary_contact' => true,
            ]],
        ];

        if ($billingAddress) {
            $contactData['billing_address'] = [
                'attention' => $name,
                'address' => trim(implode(', ', array_filter([
                    $billingAddress->address_line_1,
                    $billingAddress->address_line_2,
                ]))),
                'city' => (string) ($billingAddress->city ?? ''),
                'state' => (string) ($billingAddress->state ?? ''),
                'zip' => (string) ($billingAddress->postal_code ?? ''),
                'phone' => (string) ($billingAddress->phone ?? $phone),
            ];
            $contactData['shipping_address'] = $contactData['billing_address'];

            $treatment = strtolower(trim((string) ($billingAddress->gst_treatment ?? '')));
            $gstin = strtoupper(trim((string) ($billingAddress->pan ?? '')));
            // 2.0 stores GSTIN in pan when 15 chars; legacy used gstinuin.
            $looksLikeGstin = strlen($gstin) === 15 && preg_match('/^[0-9A-Z]{15}$/', $gstin) === 1;
            if ($looksLikeGstin && (str_contains($treatment, 'registered') || $treatment === '')) {
                $contactData['gst_treatment'] = 'business_gst';
                $contactData['gst_no'] = $gstin;
            }

            $pos = ZohoIndiaPlaceOfSupply::fromStateName($billingAddress->state ?? null);
            if ($pos !== '') {
                $contactData['place_of_contact'] = $pos;
            }
        }

        $orgId = $this->organizationId();
        $url = $this->booksBaseUrl().'/contacts?organization_id='.rawurlencode($orgId);
        $response = Http::withHeaders($this->orgHeaders($accessToken))->timeout(60)->post($url, $contactData);

        if (! $response->successful()) {
            $body = $response->json();
            $message = is_array($body)
                ? (string) ($body['message'] ?? json_encode($body))
                : $response->body();

            Log::error('Zoho Books contact create failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'email' => $email,
                'tenant_id' => $tenant->id,
            ]);

            throw new RuntimeException('Unable to create Zoho Books contact for this account: '.$message);
        }

        $contactId = $response->json('contact.contact_id');
        if (! filled($contactId)) {
            throw new RuntimeException('Unable to create Zoho Books contact for this account: Zoho returned no contact_id.');
        }

        return (string) $contactId;
    }

    private function isDuplicateContactError(string $message): bool
    {
        $normalized = strtolower($message);

        return str_contains($normalized, 'already exist')
            || str_contains($normalized, 'already exists')
            || str_contains($normalized, 'duplicate')
            || str_contains($normalized, 'contact name already')
            || str_contains($normalized, 'email already');
    }
}
