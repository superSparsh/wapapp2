<?php

declare(strict_types=1);

namespace App\Domains\Integration\Services;

use App\Domains\Account\Services\ActivityLogService;
use App\Domains\WhatsApp\Services\AlibabaCamsClient;
use App\Domains\WhatsApp\Services\CamsTemplateMediaUploader;
use App\Enums\RecordStatus;
use App\Models\WhatsappLine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class LineProfileService
{
    public const LOGO_DIRECTORY = 'line-profiles';

    public function __construct(
        private readonly ActivityLogService $activityLogService,
        private readonly AlibabaCamsClient $camsClient,
        private readonly CamsTemplateMediaUploader $mediaUploader,
    ) {}

    /** @return Collection<int, WhatsappLine> */
    public function lines(): Collection
    {
        $this->purgePlaceholderLines();

        return WhatsappLine::query()->orderByDesc('is_default')->get();
    }

    public function defaultLine(): ?WhatsappLine
    {
        $this->purgePlaceholderLines();

        return WhatsappLine::query()->where('is_default', true)->first()
            ?? WhatsappLine::query()->first();
    }

    /**
     * Sync phone numbers for a CustSpace without requiring an existing WhatsappLine.
     * Used after Embedded Signup when no real number line exists yet.
     */
    public function syncCustSpace(string $wabaId, string $custSpaceId, ?string $phoneNumberId = null): void
    {
        if (! $this->camsClient->isConfigured()) {
            throw new RuntimeException('WhatsApp provider (Alibaba CAMS) is not configured.');
        }

        $custSpaceId = trim($custSpaceId);
        $wabaId = trim($wabaId);

        if ($custSpaceId === '') {
            throw new RuntimeException('CustSpaceId is required to sync WhatsApp numbers.');
        }

        $phoneNumbers = $this->fetchSyncedPhoneNumbers($custSpaceId);

        if ($wabaId === '') {
            $wabaId = $this->wabaIdFromPhoneNumbers($phoneNumbers);
        }

        $this->upsertLinesFromPhoneNumbers($phoneNumbers, $wabaId, $custSpaceId, $phoneNumberId);
        $this->purgePlaceholderLines($wabaId, $custSpaceId);

        $webhookLines = WhatsappLine::query()
            ->where(function ($query) use ($wabaId, $custSpaceId): void {
                $query->where('alibaba_cust_space_id', $custSpaceId);
                if ($wabaId !== '') {
                    $query->orWhere('waba_id', $wabaId);
                }
            })
            ->get();

        foreach ($webhookLines as $syncedLine) {
            $this->registerPhoneWebhook($custSpaceId, (string) $syncedLine->phone);
        }

        if ($wabaId !== '') {
            $this->applyBusinessInfo($custSpaceId, $wabaId);
        }
    }

    public function businessDetails(): array
    {
        $line = $this->defaultLine();
        $profile = $line?->profile ?? [];
        $metadata = is_array($line?->metadata) ? $line->metadata : [];

        return [
            'line' => $line,
            'waba_id' => $line?->waba_id,
            'business_name' => $metadata['business_name']
                ?? $line?->display_name
                ?? tenant('company_name'),
            'phone' => $line?->phone,
            'verified' => $line?->isConnected() ?? false,
            'quality_rating' => $line?->quality_rating,
            'messaging_limit_tier' => $line?->messaging_limit_tier,
            'profile' => $profile,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateProfile(WhatsappLine $line, array $data, ?UploadedFile $logo = null, bool $removeLogo = false): WhatsappLine
    {
        $profile = $line->profile ?? [];

        $profile['email'] = $data['email'] ?? ($profile['email'] ?? null);
        $profile['website'] = $data['website'] ?? ($profile['website'] ?? null);
        $profile['address'] = $data['address'] ?? ($profile['address'] ?? null);
        $profile['description'] = $data['description'] ?? ($profile['description'] ?? null);
        $profile['about'] = $data['about'] ?? ($profile['about'] ?? null);

        if ($removeLogo) {
            $this->deleteLocalLogo($profile);
            unset($profile['logo_path'], $profile['logo_public_url']);
        }

        if ($logo) {
            $this->deleteLocalLogo($profile);
            $profile['logo_path'] = $logo->store(self::LOGO_DIRECTORY.'/'.$line->id, 'public');
            // Force a fresh OSS upload on next provider push.
            unset($profile['logo_public_url']);
        }

        $line->update(['profile' => $profile]);
        $line = $line->fresh() ?? $line;

        $this->pushProfileToProvider($line);

        $this->activityLogService->log('integration.profile.updated', [
            'subject_type' => WhatsappLine::class,
            'subject_id' => $line->id,
        ]);

        return $line->fresh() ?? $line;
    }

    /**
     * Tenant public disk is not served by /storage/... — use the auth-gated stream route.
     * Legacy absolute URLs (http/https) are returned as-is.
     */
    public function logoPreviewUrl(?string $logoPath): ?string
    {
        $logoPath = trim((string) $logoPath);
        if ($logoPath === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $logoPath) === 1) {
            return $logoPath;
        }

        $path = ltrim(str_replace('\\', '/', $logoPath), '/');
        if (Route::has('profile.integration.logos.show')) {
            return route('profile.integration.logos.show', ['path' => $path]);
        }

        return url('/profile/integration/logos/'.$path);
    }

    public function streamLogo(string $path): StreamedResponse
    {
        $path = $this->normalizeLogoPath($path);
        $disk = Storage::disk('public');

        if (! $disk->exists($path)) {
            abort(404);
        }

        $mime = (string) ($disk->mimeType($path) ?: 'application/octet-stream');

        return response()->stream(function () use ($disk, $path): void {
            $stream = $disk->readStream($path);
            if (! is_resource($stream)) {
                return;
            }

            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.basename($path).'"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Sync phone quality / limits and WABA business info from Alibaba CAMS.
     *
     * @throws RuntimeException when CAMS is not configured or the sync fails
     */
    public function syncFromProvider(WhatsappLine $line): WhatsappLine
    {
        if (! $this->camsClient->isConfigured()) {
            throw new RuntimeException('WhatsApp provider (Alibaba CAMS) is not configured.');
        }

        $wabaId = $this->resolveWabaId($line);
        $custSpaceId = $this->resolveCustSpaceId($line);

        if ($wabaId !== '') {
            if (trim((string) ($line->waba_id ?? '')) === '') {
                $line->forceFill(['waba_id' => $wabaId])->save();
            }

            $custSpaceId = $this->refreshCustSpaceId($line, $wabaId);
        }

        if ($custSpaceId === '') {
            throw new RuntimeException('No WABA ID on the WhatsApp Phone Number. Connect WhatsApp Business first.');
        }

        if (trim((string) ($line->alibaba_cust_space_id ?? '')) === '') {
            $line->forceFill(['alibaba_cust_space_id' => $custSpaceId])->save();
        }

        $phoneNumbers = $this->fetchSyncedPhoneNumbers($custSpaceId);

        if ($wabaId === '') {
            $wabaId = $this->wabaIdFromPhoneNumbers($phoneNumbers);
            if ($wabaId !== '') {
                $line->forceFill(['waba_id' => $wabaId])->save();
            }
        }

        $this->upsertLinesFromPhoneNumbers($phoneNumbers, $wabaId, $custSpaceId);
        $this->purgePlaceholderLines($wabaId, $custSpaceId);

        $webhookLines = WhatsappLine::query()
            ->where(function ($query) use ($wabaId, $custSpaceId): void {
                $query->where('alibaba_cust_space_id', $custSpaceId);
                if ($wabaId !== '') {
                    $query->orWhere('waba_id', $wabaId);
                }
            })
            ->get();

        foreach ($webhookLines as $syncedLine) {
            $this->registerPhoneWebhook($custSpaceId, (string) $syncedLine->phone);
        }

        if ($wabaId !== '') {
            $this->applyBusinessInfo($custSpaceId, $wabaId);
        }

        $this->activityLogService->log('integration.sync.completed', [
            'subject_type' => WhatsappLine::class,
            'subject_id' => $line->id,
        ]);

        return $line->fresh() ?? $line;
    }

    /**
     * Light sync for scheduled health jobs: refresh quality/tier only.
     * Skips business-info, webhook re-registration, WABA re-bind, and activity logs
     * to avoid CAMS Throttling.User and log spam.
     *
     * @throws RuntimeException when CAMS is not configured or the sync fails
     */
    public function syncQualityFromProvider(WhatsappLine $line): WhatsappLine
    {
        if (! $this->camsClient->isConfigured()) {
            throw new RuntimeException('WhatsApp provider (Alibaba CAMS) is not configured.');
        }

        $wabaId = $this->resolveWabaId($line);
        $custSpaceId = $this->resolveCustSpaceId($line);

        if ($custSpaceId === '') {
            throw new RuntimeException('No customer space on the WhatsApp Phone Number. Connect WhatsApp Business first.');
        }

        $phoneNumbers = $this->fetchSyncedPhoneNumbers($custSpaceId);

        if ($wabaId === '') {
            $wabaId = $this->wabaIdFromPhoneNumbers($phoneNumbers);
            if ($wabaId !== '') {
                $line->forceFill(['waba_id' => $wabaId])->save();
            }
        }

        $this->upsertLinesFromPhoneNumbers($phoneNumbers, $wabaId, $custSpaceId);

        return $line->fresh() ?? $line;
    }

    /**
     * Register an additional Chatapp phone number via CAMS and upsert local WhatsappLine.
     *
     * @param  array{country_code: string, phone_number: string, verified_name: string}  $data
     *
     * @throws RuntimeException
     */
    public function addChatappPhoneNumber(array $data): WhatsappLine
    {
        if (! $this->camsClient->isConfigured()) {
            throw new RuntimeException('WhatsApp provider (Alibaba CAMS) is not configured.');
        }

        $defaultLine = $this->defaultLine();
        $custSpaceId = trim((string) ($defaultLine?->alibaba_cust_space_id ?? ''));
        $wabaId = trim((string) ($defaultLine?->waba_id ?? ''));

        if ($custSpaceId === '' || $wabaId === '') {
            throw new RuntimeException('WhatsApp must be connected first (customer space is missing). Finish onboarding, then add more numbers.');
        }

        $countryCode = preg_replace('/\D+/', '', (string) $data['country_code']) ?? '';
        $nationalPhone = preg_replace('/\D+/', '', (string) $data['phone_number']) ?? '';
        $verifiedName = trim((string) $data['verified_name']);

        if ($countryCode === '' || $nationalPhone === '' || $verifiedName === '') {
            throw new RuntimeException('Country code, phone number, and display name are required.');
        }

        $response = $this->camsClient->addChatappPhoneNumber([
            'CustSpaceId' => $custSpaceId,
            'PhoneNumber' => $nationalPhone,
            'Cc' => $countryCode,
            'VerifiedName' => $verifiedName,
        ]);

        $json = $response->json();
        $code = Arr::get($json, 'Code') ?? Arr::get($json, 'code') ?? Arr::get($json, 'body.Code');
        if (! $response->successful() || ($code !== null && strtoupper((string) $code) !== 'OK')) {
            $message = (string) (Arr::get($json, 'Message') ?? Arr::get($json, 'message') ?? '');
            if ($message === '') {
                $message = $response->body() !== ''
                    ? $response->body()
                    : 'Alibaba CAMS rejected AddChatappPhoneNumber.';
            }

            throw new RuntimeException($message);
        }

        $e164 = $countryCode.$nationalPhone;
        $line = WhatsappLine::query()->where('phone', $e164)->first()
            ?? WhatsappLine::query()->where('phone', '+'.$e164)->first()
            ?? WhatsappLine::query()->where('phone', $nationalPhone)->first();

        $attributes = [
            'phone' => $e164,
            'display_name' => $verifiedName,
            'waba_id' => $wabaId,
            'alibaba_cust_space_id' => $custSpaceId,
            'status' => RecordStatus::Active,
            'metadata' => array_merge(is_array($line?->metadata) ? $line->metadata : [], [
                'provider_status' => 'pending_verification',
                'country_code' => $countryCode,
                'national_phone' => $nationalPhone,
            ]),
        ];

        if ($line) {
            $line->update($attributes);
            $line = $line->fresh() ?? $line;
        } else {
            $hasDefault = WhatsappLine::query()->where('is_default', true)->exists();
            $line = WhatsappLine::query()->create(array_merge($attributes, [
                'is_default' => ! $hasDefault,
            ]));
        }

        $this->activityLogService->log('integration.phone.added', [
            'subject_type' => WhatsappLine::class,
            'subject_id' => $line->id,
            'phone' => $e164,
        ]);

        return $line;
    }

    /**
     * Pull remote profile into local JSON (used on edit when available).
     */
    public function pullProfileFromProvider(WhatsappLine $line): WhatsappLine
    {
        if (! $this->camsClient->isConfigured() || blank($line->alibaba_cust_space_id) || blank($line->phone)) {
            return $line;
        }

        $response = $this->camsClient->queryPhoneBusinessProfile([
            'CustSpaceId' => (string) $line->alibaba_cust_space_id,
            'PhoneNumber' => $this->digitsPhone((string) $line->phone),
        ]);

        if (! $response->successful()) {
            return $line;
        }

        $data = Arr::get($response->json(), 'Data', Arr::get($response->json(), 'data', []));
        if (! is_array($data) || $data === []) {
            return $line;
        }

        $profile = $line->profile ?? [];
        $profile['email'] = Arr::get($data, 'email') ?? Arr::get($data, 'Email') ?? ($profile['email'] ?? null);
        $profile['address'] = Arr::get($data, 'address') ?? Arr::get($data, 'Address') ?? ($profile['address'] ?? null);
        $description = Arr::get($data, 'description') ?? Arr::get($data, 'Description');
        if (is_string($description)) {
            $profile['description'] = $description;
            $profile['about'] = $description;
        }
        $websites = Arr::get($data, 'websites') ?? Arr::get($data, 'Websites');
        if (is_array($websites) && isset($websites[0])) {
            $profile['website'] = is_string($websites[0]) ? $websites[0] : ($profile['website'] ?? null);
        } elseif (is_string($websites)) {
            $profile['website'] = $websites;
        }

        $remotePicture = Arr::get($data, 'profilePictureUrl')
            ?? Arr::get($data, 'ProfilePictureUrl')
            ?? Arr::get($data, 'profile_picture_url');
        if (is_string($remotePicture) && trim($remotePicture) !== '') {
            $remotePicture = trim($remotePicture);
            // Keep remote public URL for display when we have no local upload yet.
            if (blank($profile['logo_path'] ?? null) || preg_match('#^https?://#i', (string) ($profile['logo_path'] ?? '')) === 1) {
                $profile['logo_path'] = $remotePicture;
            }
            if ($this->mediaUploader->isProviderHostedUrl($remotePicture)) {
                $profile['logo_public_url'] = $remotePicture;
            }
        }

        $line->update(['profile' => $profile]);

        return $line->fresh() ?? $line;
    }

    private function pushProfileToProvider(WhatsappLine $line): void
    {
        if (! $this->camsClient->isConfigured()) {
            throw new RuntimeException('WhatsApp provider (Alibaba CAMS) is not configured.');
        }

        $custSpaceId = trim((string) ($line->alibaba_cust_space_id ?? ''));
        $phone = $this->digitsPhone((string) $line->phone);
        if ($custSpaceId === '' || $phone === '') {
            throw new RuntimeException('Missing WhatsApp customer space or phone number. Sync the line first.');
        }

        $profile = is_array($line->profile) ? $line->profile : [];
        $description = (string) ($profile['description'] ?? $profile['about'] ?? '');
        $website = (string) ($profile['website'] ?? '');
        $pictureUrl = $this->resolveProviderPictureUrl($line, $profile, $custSpaceId);

        $params = [
            'CustSpaceId' => $custSpaceId,
            'PhoneNumber' => $phone,
            'Address' => (string) ($profile['address'] ?? ''),
            'Description' => $description,
            'Email' => (string) ($profile['email'] ?? ''),
        ];

        if ($pictureUrl !== null && $pictureUrl !== '') {
            $params['ProfilePictureUrl'] = $pictureUrl;
        }

        if ($website !== '') {
            $params['Websites'] = [$website];
        }

        $response = $this->camsClient->modifyPhoneBusinessProfile($params);
        $json = $response->json();
        $code = Arr::get($json, 'Code') ?? Arr::get($json, 'code') ?? Arr::get($json, 'body.Code');
        if (! $response->successful() || ($code !== null && strtoupper((string) $code) !== 'OK')) {
            $message = (string) (Arr::get($json, 'Message') ?? Arr::get($json, 'message') ?? '');
            if ($message === '') {
                $message = $response->body() !== ''
                    ? $response->body()
                    : 'Alibaba CAMS rejected ModifyPhoneBusinessProfile.';
            }

            Log::warning('ModifyPhoneBusinessProfile failed', [
                'line_id' => $line->id,
                'body' => $response->body(),
            ]);

            throw new RuntimeException($message);
        }

        if ($pictureUrl !== null && $pictureUrl !== '' && ($profile['logo_public_url'] ?? null) !== $pictureUrl) {
            $profile['logo_public_url'] = $pictureUrl;
            $line->forceFill(['profile' => $profile])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function resolveProviderPictureUrl(WhatsappLine $line, array $profile, string $custSpaceId): ?string
    {
        $cached = trim((string) ($profile['logo_public_url'] ?? ''));
        if ($cached !== '' && $this->mediaUploader->isProviderHostedUrl($cached)) {
            return $cached;
        }

        $logoPath = trim((string) ($profile['logo_path'] ?? ''));
        if ($logoPath === '') {
            return null;
        }

        // Legacy absolute URLs — use directly when already public (or already on OSS).
        if (preg_match('#^https?://#i', $logoPath) === 1) {
            if ($this->mediaUploader->isProviderHostedUrl($logoPath)) {
                return $logoPath;
            }

            // Non-OSS https may work if Meta can fetch it (legacy CDN). Prefer OSS when local file exists.
            return $logoPath;
        }

        try {
            return $this->mediaUploader->uploadLocalPath($logoPath, $custSpaceId, basename($logoPath));
        } catch (Throwable $e) {
            Log::warning('Failed to upload line profile logo to CAMS OSS', [
                'line_id' => $line->id,
                'path' => $logoPath,
                'error' => $e->getMessage(),
            ]);

            throw new RuntimeException(
                'Could not upload business logo for WhatsApp. '.$e->getMessage()
            );
        }
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function deleteLocalLogo(array $profile): void
    {
        $logoPath = trim((string) ($profile['logo_path'] ?? ''));
        if ($logoPath === '' || preg_match('#^https?://#i', $logoPath) === 1) {
            return;
        }

        Storage::disk('public')->delete($logoPath);
    }

    private function normalizeLogoPath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        $path = preg_replace('#\.\./#', '', $path) ?? $path;

        if (! str_starts_with($path, self::LOGO_DIRECTORY.'/')) {
            abort(404);
        }

        return $path;
    }

    private function resolveWabaId(WhatsappLine $line): string
    {
        $candidates = array_merge(
            [$line->waba_id],
            WhatsappLine::query()->orderByDesc('is_default')->pluck('waba_id')->all(),
        );

        foreach ($candidates as $value) {
            $id = trim((string) $value);
            if ($id !== '') {
                return $id;
            }
        }

        $metadata = is_array($line->metadata) ? $line->metadata : [];
        foreach (['waba_id', 'WabaId', 'wabaId'] as $key) {
            $id = trim((string) ($metadata[$key] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        return '';
    }

    private function resolveCustSpaceId(WhatsappLine $line): string
    {
        $candidates = array_merge(
            [$line->alibaba_cust_space_id],
            WhatsappLine::query()->orderByDesc('is_default')->pluck('alibaba_cust_space_id')->all(),
        );

        foreach ($candidates as $value) {
            $id = trim((string) $value);
            if ($id !== '') {
                return $id;
            }
        }

        $metadata = is_array($line->metadata) ? $line->metadata : [];
        foreach (['alibaba_cust_space_id', 'cust_space_id', 'CustSpaceId', 'custSpaceId'] as $key) {
            $id = trim((string) ($metadata[$key] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        return '';
    }

    /**
     * @param  list<array<string, mixed>>  $phoneNumbers
     */
    private function wabaIdFromPhoneNumbers(array $phoneNumbers): string
    {
        foreach ($phoneNumbers as $item) {
            foreach (['wabaId', 'WabaId', 'waba_id'] as $key) {
                $id = trim((string) (Arr::get($item, $key) ?? ''));
                if ($id !== '') {
                    return $id;
                }
            }
        }

        return '';
    }

    private function refreshCustSpaceId(WhatsappLine $line, string $wabaId): string
    {
        $existing = $this->resolveCustSpaceId($line);

        $response = $this->camsClient->chatappBindWaba([
            'WabaId' => $wabaId,
        ]);

        if (! $response->successful()) {
            if ($existing !== '') {
                return $existing;
            }

            throw new RuntimeException('Failed to bind WABA / refresh CustSpaceId: '.$response->body());
        }

        $json = $response->json();
        $custSpaceId = (string) (
            Arr::get($json, 'Data.CustSpaceId')
            ?? Arr::get($json, 'Data.custSpaceId')
            ?? Arr::get($json, 'data.custSpaceId')
            ?? Arr::get($json, 'data.CustSpaceId')
            ?? ''
        );

        if ($custSpaceId === '') {
            if ($existing !== '') {
                return $existing;
            }

            throw new RuntimeException('CAMS bind WABA did not return CustSpaceId.');
        }

        WhatsappLine::query()
            ->where('waba_id', $wabaId)
            ->update(['alibaba_cust_space_id' => $custSpaceId]);

        return $custSpaceId;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchSyncedPhoneNumbers(string $custSpaceId): array
    {
        $response = $this->camsClient->chatappSyncPhoneNumber([
            'CustSpaceId' => $custSpaceId,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('ChatappSyncPhoneNumber failed: '.$response->body());
        }

        $json = $response->json();
        $phones = Arr::get($json, 'PhoneNumbers')
            ?? Arr::get($json, 'phoneNumbers')
            ?? Arr::get($json, 'Data.PhoneNumbers')
            ?? Arr::get($json, 'Data.phoneNumbers')
            ?? [];

        if (! is_array($phones)) {
            throw new RuntimeException('ChatappSyncPhoneNumber returned no phone numbers.');
        }

        /** @var list<array<string, mixed>> $normalized */
        $normalized = [];
        foreach ($phones as $phone) {
            if (is_array($phone)) {
                $normalized[] = $phone;
            } elseif (is_object($phone)) {
                $normalized[] = (array) $phone;
            }
        }

        return $normalized;
    }

    /**
     * @param  list<array<string, mixed>>  $phoneNumbers
     */
    private function upsertLinesFromPhoneNumbers(
        array $phoneNumbers,
        string $wabaId,
        string $custSpaceId,
        ?string $phoneNumberId = null,
    ): void {
        foreach ($phoneNumbers as $item) {
            $phone = $this->digitsPhone((string) (
                Arr::get($item, 'phoneNumber')
                ?? Arr::get($item, 'PhoneNumber')
                ?? ''
            ));
            if ($phone === '' || WhatsappLine::isPlaceholderPhone($phone)) {
                continue;
            }

            $quality = Arr::get($item, 'qualityRating') ?? Arr::get($item, 'QualityRating');
            $tier = Arr::get($item, 'messagingLimitTier') ?? Arr::get($item, 'MessagingLimitTier');
            $verifiedName = Arr::get($item, 'verifiedName') ?? Arr::get($item, 'VerifiedName');
            $status = Arr::get($item, 'status') ?? Arr::get($item, 'Status');

            $line = WhatsappLine::query()->where('phone', $phone)->first()
                ?? WhatsappLine::query()->where('phone', '+'.$phone)->first()
                ?? $this->findPlaceholderLineForReuse($wabaId, $custSpaceId);

            $oldQuality = $line?->quality_rating;

            $attributes = [
                'phone' => $phone,
                'alibaba_cust_space_id' => $custSpaceId,
                'quality_rating' => is_scalar($quality) ? (string) $quality : null,
                'messaging_limit_tier' => is_scalar($tier) ? (string) $tier : null,
                'status' => RecordStatus::Active,
            ];

            if ($wabaId !== '') {
                $attributes['waba_id'] = $wabaId;
            }

            if ($phoneNumberId) {
                $attributes['alibaba_phone_number_id'] = $phoneNumberId;
            }

            if (is_string($verifiedName) && $verifiedName !== '') {
                $attributes['display_name'] = $verifiedName;
            }

            $metadata = is_array($line?->metadata) ? $line->metadata : [];
            if (is_scalar($status)) {
                $metadata['provider_status'] = (string) $status;
            }
            $attributes['metadata'] = $metadata;

            if ($line) {
                $line->update($attributes);
                $line->refresh();
            } else {
                $hasDefault = WhatsappLine::query()->where('is_default', true)->exists();
                $line = WhatsappLine::query()->create(array_merge($attributes, [
                    'display_name' => is_string($verifiedName) && $verifiedName !== '' ? $verifiedName : $phone,
                    'is_default' => ! $hasDefault,
                ]));
            }

            try {
                $tenantId = (string) (tenant('id') ?? '');
                if ($tenantId !== '') {
                    app(\App\Domains\Operations\Services\WhatsAppHealthAlertService::class)
                        ->recordLine($line, $tenantId, $oldQuality);
                }
            } catch (\Throwable $e) {
                Log::warning('WA health alert after line sync failed', ['error' => $e->getMessage()]);
            }
        }
    }

    private function findPlaceholderLineForReuse(string $wabaId, string $custSpaceId): ?WhatsappLine
    {
        return WhatsappLine::query()
            ->withPlaceholders()
            ->orderByDesc('is_default')
            ->get()
            ->first(function (WhatsappLine $line) use ($wabaId, $custSpaceId): bool {
                if (! $line->isPlaceholder()) {
                    return false;
                }

                if ($custSpaceId !== '' && (string) $line->alibaba_cust_space_id === $custSpaceId) {
                    return true;
                }

                return $wabaId !== '' && (string) $line->waba_id === $wabaId;
            });
    }

    /**
     * Remove temporary "pending…" WhatsApp lines created during onboarding.
     */
    public function purgePlaceholderLines(?string $wabaId = null, ?string $custSpaceId = null): int
    {
        $query = WhatsappLine::query()
            ->withPlaceholders()
            ->where(function ($builder): void {
                $builder->where('phone', 'like', 'pending%')
                    ->orWhere('phone', 'like', '+pending%');
            });

        $scoped = ($wabaId !== null && $wabaId !== '') || ($custSpaceId !== null && $custSpaceId !== '');
        if ($scoped) {
            $query->where(function ($builder) use ($wabaId, $custSpaceId): void {
                if ($custSpaceId !== null && $custSpaceId !== '') {
                    $builder->where('alibaba_cust_space_id', $custSpaceId);
                }
                if ($wabaId !== null && $wabaId !== '') {
                    $builder->orWhere('waba_id', $wabaId);
                }
            });
        }

        $deleted = 0;
        foreach ($query->get() as $line) {
            if (! $line->isPlaceholder()) {
                continue;
            }

            $wasDefault = (bool) $line->is_default;
            $line->delete();
            $deleted++;

            if ($wasDefault) {
                $next = WhatsappLine::query()->orderByDesc('id')->first();
                if ($next && ! $next->is_default) {
                    $next->forceFill(['is_default' => true])->save();
                }
            }
        }

        return $deleted;
    }

    private function registerPhoneWebhook(string $custSpaceId, string $phone): void
    {
        if (WhatsappLine::isPlaceholderPhone($phone)) {
            return;
        }

        $digits = $this->digitsPhone($phone);
        if ($digits === '') {
            return;
        }

        $base = rtrim((string) config('app.url'), '/');
        $response = $this->camsClient->updatePhoneWebhook([
            'CustSpaceId' => $custSpaceId,
            'PhoneNumber' => $digits,
            'StatusCallbackUrl' => $base.'/api/v1/status-uplink/alibaba',
            'UpCallbackUrl' => $base.'/api/v1/message-uplink/alibaba',
        ]);

        if (! $response->successful()) {
            Log::warning('UpdatePhoneWebhook failed', [
                'phone' => $digits,
                'body' => $response->body(),
            ]);
        }
    }

    private function applyBusinessInfo(string $custSpaceId, string $wabaId): void
    {
        $response = $this->camsClient->queryWabaBusinessInfo([
            'CustSpaceId' => $custSpaceId,
            'WabaId' => $wabaId,
        ]);

        if (! $response->successful()) {
            Log::warning('QueryWabaBusinessInfo failed', ['body' => $response->body()]);

            return;
        }

        $data = Arr::get($response->json(), 'Data')
            ?? Arr::get($response->json(), 'data')
            ?? [];

        if (! is_array($data) || $data === []) {
            return;
        }

        $businessName = Arr::get($data, 'businessName') ?? Arr::get($data, 'BusinessName');
        $businessId = Arr::get($data, 'businessId') ?? Arr::get($data, 'BusinessId');
        $verification = Arr::get($data, 'verificationStatus') ?? Arr::get($data, 'VerificationStatus');
        $vertical = Arr::get($data, 'vertical') ?? Arr::get($data, 'Vertical');

        $default = WhatsappLine::query()->where('waba_id', $wabaId)->orderByDesc('is_default')->first();
        if (! $default) {
            return;
        }

        $metadata = is_array($default->metadata) ? $default->metadata : [];
        if (is_string($businessName) && $businessName !== '') {
            $metadata['business_name'] = $businessName;
        }
        if (is_scalar($businessId)) {
            $metadata['business_id'] = (string) $businessId;
        }
        if (is_scalar($verification)) {
            $metadata['business_verification_status'] = (string) $verification;
        }
        if (is_scalar($vertical)) {
            $metadata['vertical'] = (string) $vertical;
        }

        $default->metadata = $metadata;
        $default->save();
    }

    private function digitsPhone(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }
}
