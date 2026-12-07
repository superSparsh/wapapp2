<?php

use App\Domains\Announcements\Http\Controllers\FeatureAnnouncementController;
use App\Domains\Admin\Http\Controllers\CustomerReadinessController;
use App\Domains\AiBot\Http\Controllers\AiBotController;
use App\Domains\AiBot\Http\Controllers\AiBusinessInfoController;
use App\Domains\AiBot\Http\Controllers\AiProviderKeyController;
use App\Domains\AiBot\Http\Controllers\KnowledgeBaseController;
use App\Domains\AiBot\Http\Controllers\OpenAiKeyController;
use App\Domains\Audience\Http\Controllers\PublicEmbeddedFormController;
use App\Domains\Audience\Http\Controllers\PublicUnsubscribeController;
use App\Domains\Automation\Http\Controllers\AutomationAiCreateController;
use App\Domains\AutomationEvents\Http\Controllers\AutomationEventController;
use App\Domains\Chatbot\Http\Controllers\ChatbotBuilderSupportController;
use App\Domains\Chatbot\Http\Controllers\ChatbotFlowBuilderController;
use App\Domains\Chatbot\Http\Controllers\ChatbotFlowController;
use App\Domains\Commerce\Http\Controllers\CommerceController;
use App\Domains\Dashboard\Http\Controllers\DashboardController;
use App\Domains\Drip\Http\Controllers\DripAudienceController;
use App\Domains\Drip\Http\Controllers\DripCampaignController;
use App\Domains\Drip\Http\Controllers\DripDesignController;
use App\Domains\Drip\Http\Controllers\DripFlowBuilderController;
use App\Domains\Drip\Http\Controllers\DripInsightsController;
use App\Domains\Drip\Http\Controllers\DripStatisticsController;
use App\Domains\FormBuilder\Http\Controllers\FormApiController;
use App\Domains\FormBuilder\Http\Controllers\FormBuilderController;
use App\Domains\FormBuilder\Http\Controllers\PublicFormController;
use App\Domains\HelpCenter\Http\Controllers\FaqController;
use App\Domains\HelpCenter\Http\Controllers\TutorialController;
use App\Domains\Inbox\Http\Controllers\InboxController;
use App\Domains\Inbox\Services\InboxService;
use App\Domains\Notifications\Http\Controllers\DeviceTokenController;
use App\Domains\Integration\Http\Controllers\LineLoginController;
use App\Domains\Integration\Http\Controllers\OnboardingController;
use App\Domains\Team\Http\Controllers\ManagerSettingsController;
use App\Domains\Team\Http\Controllers\ManagerTeamController;
use App\Domains\Team\Http\Controllers\OwnerTeamSettingsController;
use App\Domains\Team\Http\Controllers\TeamController;
use App\Domains\Team\Http\Controllers\TeamImpersonationController;
use App\Domains\Team\Http\Controllers\TeamImportController;
use App\Domains\Templates\Http\Controllers\InteractiveMessageController;
use App\Domains\Templates\Http\Controllers\TemplateAiController;
use App\Domains\Templates\Http\Controllers\TemplateApiController;
use App\Domains\Templates\Http\Controllers\TemplateBuilderController;
use App\Domains\Templates\Http\Controllers\TemplateController;
use App\Domains\Templates\Http\Controllers\TemplateVariableController;
use App\Domains\ThirdParty\Http\Controllers\CalendlyController;
use App\Domains\ThirdParty\Http\Controllers\GoogleCalendarBookingController;
use App\Domains\ThirdParty\Http\Controllers\GoogleCalendarController;
use App\Domains\ThirdParty\Http\Controllers\ShopifyController;
use App\Domains\ThirdParty\Http\Controllers\WebsiteTrackingController;
use App\Domains\ThirdParty\Http\Controllers\WooCommerceController;
use App\Domains\TriggerTemplate\Http\Controllers\TriggerTemplateController;
use App\Domains\Webhooks\Http\Controllers\WebhookDeliveryController;
use App\Domains\Webhooks\Http\Controllers\WebhookSubscriptionController;
use App\Http\Controllers\GlobalSearchController;
use App\Models\Template;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByPath;

Route::get('/', function () {
    if (auth('web')->check() || auth('team')->check()) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('login');
});

Route::get('/manifest.webmanifest', function () {
    $path = resource_path('pwa/manifest.webmanifest');
    abort_unless(is_file($path), 404);

    return response((string) file_get_contents($path), 200, [
        'Content-Type' => 'application/manifest+json; charset=utf-8',
        'Cache-Control' => 'no-cache, must-revalidate',
    ]);
})->name('pwa.manifest');

Route::get('/tutorial-video/{filename}', [TutorialController::class, 'stream'])
    ->where('filename', '[^/]+')
    ->name('tutorials.stream');

Route::get('/tutorials', [TutorialController::class, 'index'])
    ->middleware('tutorials.public')
    ->name('tutorials.index');

Route::get('/unsubscribe-list/{token}', [PublicUnsubscribeController::class, 'show'])
    ->where('token', '[^/]+')
    ->name('unsubscribe.show');
Route::post('/unsubscribe-list/{token}', [PublicUnsubscribeController::class, 'store'])
    ->where('token', '[^/]+')
    ->name('unsubscribe.store');

// Profile routes moved to routes/account.php

// Public Line Login (no auth - anyone with the link can log in as a specific number)
Route::middleware('tenancy.session')->group(function () {
    Route::get('/line-login', [LineLoginController::class, 'showForm'])->name('line.login');
    Route::post('/line-login', [LineLoginController::class, 'login'])->name('line.login.submit');

    // Public webhooks (no auth)
    Route::post('/webhook/calendly', [CalendlyController::class, 'receiveWebhook'])->name('calendly.webhook');
    Route::post('/webhook/google-calendar', [GoogleCalendarController::class, 'receiveWebhook'])->name('google-calendar.webhook');

    // Google Calendar public booking page
    Route::prefix('book/google')->name('google-calendar.booking.')->group(function () {
        Route::get('/{slug}', [GoogleCalendarBookingController::class, 'show'])->name('show');
        Route::get('/{slug}/availability', [GoogleCalendarBookingController::class, 'availability'])->name('availability');
        Route::post('/{slug}', [GoogleCalendarBookingController::class, 'book'])->name('book');
    });
});

// Public commerce payment callback (Razorpay - no auth; tenant from query)
Route::middleware('web')->group(function () {
    Route::get('/commerce/payments/callback', [CommerceController::class, 'paymentCallback'])
        ->name('commerce.payment.callback');
});

// Public customer readiness form (no auth, no tenancy - stored centrally).
// Blade files and route names match legacy so the imported pages work unchanged.
Route::middleware('web')->group(function () {
    Route::get('/customer-readiness', [CustomerReadinessController::class, 'create'])
        ->name('customer.readiness');
    Route::post('/customer-readiness', [CustomerReadinessController::class, 'store'])
        ->name('customer.readiness.store');
    Route::post('/customer-readiness/validate-facebook-page', [CustomerReadinessController::class, 'validateFacebookPage'])
        ->name('customer.readiness.validate.facebook-page');
    Route::post('/customer-readiness/validate-business-email', [CustomerReadinessController::class, 'validateBusinessEmail'])
        ->name('customer.readiness.validate.business-email');
    Route::post('/customer-readiness/validate-website', [CustomerReadinessController::class, 'validateWebsite'])
        ->name('customer.readiness.validate.website');
    Route::post('/customer-readiness/extract-registration', [CustomerReadinessController::class, 'extractRegistration'])
        ->name('customer.readiness.extract.registration');
    Route::get('/customer-readiness/result', [CustomerReadinessController::class, 'result'])
        ->name('customer.readiness.result');
});

// JSON API (same payload as web form - for SPA / imported frontends)
Route::middleware('web')->post('/api/customer-readiness', [CustomerReadinessController::class, 'storeApi'])
    ->name('api.customer-readiness.store');

// Public form routes (Form Builder - no auth - tenant resolved from path)
Route::middleware([InitializeTenancyByPath::class])
    ->prefix('form/{tenant}')
    ->name('public.form.')
    ->group(function () {
        Route::get('/logo/{path}', [PublicFormController::class, 'showLogo'])
            ->where('path', '.*')
            ->name('logo');
        Route::get('/{slug}', [PublicFormController::class, 'show'])->name('show');
        Route::post('/{slug}/submit', [PublicFormController::class, 'submit'])->name('submit');
        Route::post('/{slug}/ocr', [PublicFormController::class, 'ocr'])->name('ocr');
        Route::get('/{slug}/embed.js', [PublicFormController::class, 'embedJs'])->name('embed');
    });

// Public WhatsApp Flow JSON for CAMS FilePath (no auth - tenant from path)
Route::middleware([InitializeTenancyByPath::class])
    ->get('/whatsapp-flow-assets/{tenant}/{uuid}.json', [\App\Domains\WhatsappFlow\Http\Controllers\WhatsappFlowPublicAssetController::class, 'show'])
    ->where('uuid', '[0-9a-fA-F\-]{36}')
    ->name('whatsapp-flows.public-asset');

// Audience Embedded Form (list fields) - separate from Form Builder
Route::middleware([InitializeTenancyByPath::class])
    ->prefix('lists/{tenant}/{list}')
    ->name('public.list.')
    ->group(function () {
        Route::get('/embedded-form', [PublicEmbeddedFormController::class, 'show'])->name('embedded-form');
        Route::get('/embedded-form-preview', [PublicEmbeddedFormController::class, 'preview'])->name('embedded-form.preview');
        Route::post('/embedded-form-subscribe', [PublicEmbeddedFormController::class, 'subscribe'])->name('embedded-form.subscribe');
        Route::post('/embedded-form-subscribe-captcha', [PublicEmbeddedFormController::class, 'subscribe'])->name('embedded-form.subscribe-captcha');
    });

Route::middleware(['tenancy.session', 'auth:web,team', '2fa', 'team.redirect-dashboard', 'waba.bound', 'line.context'])->group(function () {
    // WhatsApp Embedded Signup onboarding (allowlisted inside EnsureWabaBound)
    Route::middleware('team.owner')->group(function () {
        Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding.start');
        Route::get('/onboarding/business', [OnboardingController::class, 'business'])->name('onboarding.business');
        Route::get('/onboarding/connect', [OnboardingController::class, 'connect'])->name('onboarding.connect');
        Route::get('/onboarding/finish', [OnboardingController::class, 'finish'])->name('onboarding.finish');
        Route::get('/integrations/isv-terms', [OnboardingController::class, 'isvTerms'])->name('onboarding.isv-terms');
        Route::post('/integrations/add-isv-terms', [OnboardingController::class, 'storeIsvTerms'])->name('onboarding.add-isv-terms');
        Route::post('/integrations/embed-data', [OnboardingController::class, 'embedData'])->name('onboarding.embed-data');
    });

    Route::get('/api/search', GlobalSearchController::class)->name('search');

    Route::post('/automation/ai-create', AutomationAiCreateController::class)->name('automation.ai-create');

    Route::middleware('team.owner')->group(function () {
        Route::prefix('dashboard')->group(function () {
            Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
            Route::get('/credits', [DashboardController::class, 'credits'])->name('dashboard.credits');
            Route::get('/campaign-review', [DashboardController::class, 'campaignReview'])->name('dashboard.campaign-review');
            Route::get('/analytics', [DashboardController::class, 'analytics'])->name('dashboard.analytics');
            Route::get('/overview', [DashboardController::class, 'overview'])->name('dashboard.overview');
            Route::get('/campaigns', [DashboardController::class, 'campaigns'])->name('dashboard.campaigns');
            Route::get('/wallet', [DashboardController::class, 'wallet'])->name('dashboard.wallet');
            Route::get('/wallet/export', [DashboardController::class, 'exportWallet'])->name('dashboard.wallet.export');
            Route::get('/wallet/campaigns', [DashboardController::class, 'walletCampaigns'])->name('dashboard.wallet.campaigns');
            Route::get('/wallet/campaigns/{campaign}', [DashboardController::class, 'walletCampaign'])->name('dashboard.wallet.campaign');
            Route::get('/wallet/campaigns/{campaign}/export', [DashboardController::class, 'exportWalletCampaign'])->name('dashboard.wallet.campaign.export');
        });

        Route::prefix('features')->name('announcements.')->group(function () {
            Route::get('/', [FeatureAnnouncementController::class, 'index'])->name('features');
            Route::post('/{announcement}/request', [FeatureAnnouncementController::class, 'requestActivation'])->name('features.request');
        });
    });

    Route::middleware('team.permission:chatbot_read')->group(function () {
        Route::prefix('automation/chatbot')->name('chatbot.')->group(function () {
            Route::get('/', [ChatbotFlowController::class, 'index'])->name('index');
            Route::get('/create', [ChatbotFlowController::class, 'create'])->name('create');
            Route::post('/', [ChatbotFlowController::class, 'store'])->name('store');
            Route::post('/bulk-destroy', [ChatbotFlowController::class, 'bulkDestroy'])->name('bulk-destroy');
            Route::post('/import', [ChatbotFlowBuilderController::class, 'import'])->name('import');
            Route::get('/media/{path}', [ChatbotBuilderSupportController::class, 'showMedia'])
                ->where('path', '.*')
                ->name('media.show');

            Route::get('/modals/list-message', fn () => view('automation.modals.list-message'))->name('modals.list-message');
            Route::get('/modals/buttons-message', fn () => view('automation.modals.buttons-message'))->name('modals.buttons-message');
            Route::get('/modals/single-product', fn () => view('automation.modals.single-product'))->name('modals.single-product');
            Route::get('/modals/multi-product', fn () => view('automation.modals.multi-product'))->name('modals.multi-product');

            Route::get('/{chatbotFlow}', [ChatbotFlowController::class, 'show'])->name('show');
            Route::get('/{chatbotFlow}/edit', [ChatbotFlowController::class, 'edit'])->name('edit');
            Route::put('/{chatbotFlow}', [ChatbotFlowController::class, 'update'])->name('update');
            Route::delete('/{chatbotFlow}', [ChatbotFlowController::class, 'destroy'])->name('destroy');
            Route::patch('/{chatbotFlow}/toggle', [ChatbotFlowController::class, 'toggle'])->name('toggle');
            Route::post('/{chatbotFlow}/publish', [ChatbotFlowController::class, 'publish'])->name('publish');
            Route::post('/{chatbotFlow}/duplicate', [ChatbotFlowController::class, 'duplicate'])->name('duplicate');
            Route::get('/{chatbotFlow}/stats', [ChatbotFlowController::class, 'stats'])->name('stats');

            Route::get('/{chatbotFlow}/builder-data', [ChatbotFlowBuilderController::class, 'builderData'])->name('builder-data');
            Route::get('/{chatbotFlow}/data', [ChatbotFlowBuilderController::class, 'getData'])->name('data');
            Route::post('/{chatbotFlow}/data', [ChatbotFlowBuilderController::class, 'saveData'])->name('data.save');
            Route::post('/{chatbotFlow}/clear-cache', [ChatbotFlowBuilderController::class, 'clearCache'])->name('clear-cache');
            Route::post('/{chatbotFlow}/import', [ChatbotFlowBuilderController::class, 'importToFlow'])->name('import.flow');
            Route::get('/{chatbotFlow}/export', [ChatbotFlowBuilderController::class, 'export'])->name('export');
            Route::post('/media-upload', [ChatbotBuilderSupportController::class, 'mediaUpload'])->name('media-upload');
        });

        // Legacy chatbot builder API aliases (used by ported React modules)
        Route::post('/chatbotfileupload', [ChatbotBuilderSupportController::class, 'mediaUpload']);
        Route::post('/inbox/fileuploadinpublic', [ChatbotBuilderSupportController::class, 'publicFileUpload']);
        Route::get('/getCatalogData', [ChatbotBuilderSupportController::class, 'catalogData']);
        Route::get('/getProductData', [ChatbotBuilderSupportController::class, 'productData']);
        Route::get('/getflowData', [ChatbotBuilderSupportController::class, 'flowData'])->name('getflowData');
        Route::get('/getflowJsonCode/{flowIdentifier}', [ChatbotBuilderSupportController::class, 'flowJsonCode'])->name('getflowJsonCode');
        Route::get('/template-cards/{template}', [ChatbotBuilderSupportController::class, 'templateCards']);
        Route::post('/api/test-webhook', [ChatbotBuilderSupportController::class, 'testWebhook']);

        Route::prefix('automation')->name('automation.')->group(function () {
            Route::get('/', fn () => view('automation.index'))->name('index');
            Route::redirect('/chatbot-legacy', '/automation/chatbot')->name('chatbot');
            Route::redirect('/chatbot/flow', '/automation/chatbot')->name('chatbot.flow');
            Route::redirect('/chatbot/builder', '/automation/chatbot')->name('chatbot.builder');
        });
    });

    Route::middleware('team.permission:drip_read')->group(function () {
        Route::prefix('automation')->name('automation.')->group(function () {
            Route::redirect('/drip-legacy', '/automation/drip')->name('drip');

            Route::prefix('drip')->name('drip.')->group(function () {
                Route::get('/', [DripCampaignController::class, 'index'])->name('index');
                Route::get('/create', [DripCampaignController::class, 'create'])->name('create');
                Route::post('/', [DripCampaignController::class, 'store'])->name('store');
                Route::post('/bulk-destroy', [DripCampaignController::class, 'bulkDestroy'])->name('bulk-destroy');
                Route::get('/{campaign}', [DripCampaignController::class, 'show'])->name('show');
                Route::delete('/{campaign}', [DripCampaignController::class, 'destroy'])->name('destroy');
                Route::patch('/{campaign}/toggle', [DripCampaignController::class, 'toggle'])->name('toggle');
                Route::post('/{campaign}/duplicate', [DripCampaignController::class, 'duplicate'])->name('duplicate');

                Route::get('/{campaign}/design', [DripDesignController::class, 'edit'])->name('design');
                Route::put('/{campaign}/design', [DripDesignController::class, 'update'])->name('design.update');

                Route::get('/{campaign}/statistics', [DripStatisticsController::class, 'overview'])->name('statistics');
                Route::get('/{campaign}/statistics/detail', [DripStatisticsController::class, 'detail'])->name('statistics.detail');
                Route::get('/{campaign}/statistics/export', [DripStatisticsController::class, 'export'])->name('statistics.export');

                Route::get('/{campaign}/insights', [DripInsightsController::class, 'show'])->name('insights');

                Route::get('/{campaign}/audience', [DripAudienceController::class, 'contacts'])->name('audience');
                Route::get('/{campaign}/audience/empty', [DripAudienceController::class, 'timeline'])->name('audience-empty');
                Route::post('/{campaign}/audience/trigger', [DripAudienceController::class, 'trigger'])->name('audience.trigger');

                Route::get('/{campaign}/flow/data', [DripFlowBuilderController::class, 'getData'])->name('flow.data');
                Route::post('/{campaign}/flow/data', [DripFlowBuilderController::class, 'saveData'])->name('flow.save');
            });
        });
    });

    Route::middleware('team.permission:whatsapp_flow_read')->group(function () {
        Route::prefix('automation')->name('automation.')->group(function () {
            Route::redirect('/flows', '/whatsapp-flows')->name('flows');
        });

        require __DIR__.'/whatsapp-flows.php';
    });

    Route::middleware('team.owner')->group(function () {
        Route::prefix('automation')->name('automation.')->group(function () {
            Route::prefix('events')->name('events.')->group(function () {
                Route::get('/', [AutomationEventController::class, 'index'])->name('index');
                Route::post('/', [AutomationEventController::class, 'store'])->name('store');
                Route::post('/bulk-destroy', [AutomationEventController::class, 'bulkDestroy'])->name('bulk-destroy');
                Route::delete('/{automationEvent}', [AutomationEventController::class, 'destroy'])->name('destroy');
            });
        });

        Route::prefix('trigger-template')->name('trigger-template.')->group(function () {
            Route::get('/', [TriggerTemplateController::class, 'index'])->name('index');
            Route::post('/', [TriggerTemplateController::class, 'store'])->name('store');
            Route::post('/bulk-destroy', [TriggerTemplateController::class, 'bulkDestroy'])->name('bulk-destroy');
            Route::delete('/{triggerVariable}', [TriggerTemplateController::class, 'destroy'])->name('destroy');
        });

        Route::get('/faqs', [FaqController::class, 'index'])->name('faqs.index');
        Route::get('/faqs/{slug}', [FaqController::class, 'index'])->name('faqs.show');

        Route::prefix('openai-key')->name('openai-key.')->group(function () {
            Route::get('/', [OpenAiKeyController::class, 'index'])->name('index');
            Route::post('/bots', [OpenAiKeyController::class, 'storeBot'])->name('bots.store');
            Route::post('/bots/{ai_bot}/toggle-default', [OpenAiKeyController::class, 'toggleDefault'])->name('bots.toggle-default');
            Route::delete('/bots/{ai_bot}', [OpenAiKeyController::class, 'destroyBot'])->name('bots.destroy');
            Route::post('/provider-keys', [OpenAiKeyController::class, 'storeProviderKey'])->name('provider-keys.store');
            Route::match(['get', 'post'], '/provider-keys/models', [OpenAiKeyController::class, 'listProviderModels'])->name('provider-keys.models');
            Route::post('/provider-keys/{provider_key}/validate', [OpenAiKeyController::class, 'validateProviderKey'])->name('provider-keys.validate');
            Route::delete('/provider-keys/{provider_key}', [OpenAiKeyController::class, 'destroyProviderKey'])->name('provider-keys.destroy');
            Route::post('/test-bot', [OpenAiKeyController::class, 'testBot'])->name('test-bot');
            Route::post('/settings', [OpenAiKeyController::class, 'saveSettings'])->name('settings.save');
            Route::delete('/usage', [OpenAiKeyController::class, 'clearUsage'])->name('usage.clear');

            // Knowledge Base - proxy to Python/Chroma (legacy parity). No MySQL KB store.
            Route::get('/knowledge_base', [KnowledgeBaseController::class, 'index'])->name('knowledge-base');
            Route::get('/knowledge_base_download', [KnowledgeBaseController::class, 'download'])->name('knowledge-base.download');
            Route::get('/client_storage_info', [KnowledgeBaseController::class, 'storageInfo'])->name('knowledge-base.storage');
            Route::delete('/clear_client_data', [KnowledgeBaseController::class, 'clear'])->name('knowledge-base.clear');
            Route::match(['delete', 'post'], '/knowledge_base/documents/delete', [KnowledgeBaseController::class, 'deleteDocument'])->name('knowledge-base.delete-document');
            Route::post('/add_manual_content', [KnowledgeBaseController::class, 'addManualContent'])->name('knowledge-base.add-manual');
            Route::post('/upload_file', [KnowledgeBaseController::class, 'uploadFile'])->name('knowledge-base.upload');
            Route::post('/scrape_website', [KnowledgeBaseController::class, 'scrapeWebsite'])->name('knowledge-base.scrape');
            Route::post('/extract_text_from_file', [KnowledgeBaseController::class, 'extractText'])->name('knowledge-base.extract');
            Route::post('/structure_text', [KnowledgeBaseController::class, 'structureText'])->name('knowledge-base.structure');
            Route::post('/process_query', [KnowledgeBaseController::class, 'processQuery'])->name('knowledge-base.query');
            Route::post('/bots/{ai_bot}/reindex', [KnowledgeBaseController::class, 'reindex'])->name('bots.reindex');
        });

        // Legacy-style top-level aliases (same handlers)
        Route::get('/knowledge_base', [KnowledgeBaseController::class, 'index'])->name('knowledge_base');
        Route::get('/knowledge_base_download', [KnowledgeBaseController::class, 'download'])->name('knowledge_base_download');
        Route::get('/client_storage_info', [KnowledgeBaseController::class, 'storageInfo'])->name('client_storage_info');
        Route::delete('/clear_client_data', [KnowledgeBaseController::class, 'clear'])->name('clear_client_data');
        Route::match(['delete', 'post'], '/knowledge_base/documents/delete', [KnowledgeBaseController::class, 'deleteDocument'])->name('knowledge_base_delete_document');
        Route::post('/add_manual_content', [KnowledgeBaseController::class, 'addManualContent'])->name('add_manual_content');
        Route::post('/upload_file', [KnowledgeBaseController::class, 'uploadFile'])->name('upload_file');
        Route::post('/scrape_website', [KnowledgeBaseController::class, 'scrapeWebsite'])->name('scrape_website');
        Route::post('/extract_text_from_file', [KnowledgeBaseController::class, 'extractText'])->name('extract_text_from_file');
        Route::post('/structure_text', [KnowledgeBaseController::class, 'structureText'])->name('structure_text');
        Route::post('/process_query', [KnowledgeBaseController::class, 'processQuery'])->name('process_query');

        Route::prefix('ai-bots')->name('ai-bots.')->group(function () {
            Route::get('/', [AiBotController::class, 'index'])->name('index');
            Route::get('/create', [AiBotController::class, 'create'])->name('create');
            Route::post('/', [AiBotController::class, 'store'])->name('store');
            Route::post('/bulk-destroy', [AiBotController::class, 'bulkDestroy'])->name('bulk-destroy');

            Route::prefix('provider-keys')->name('provider-keys.')->group(function () {
                Route::get('/', [AiProviderKeyController::class, 'index'])->name('index');
                Route::post('/', [AiProviderKeyController::class, 'store'])->name('store');
                Route::put('/{provider_key}', [AiProviderKeyController::class, 'update'])->name('update');
                Route::delete('/{provider_key}', [AiProviderKeyController::class, 'destroy'])->name('destroy');
                Route::post('/{provider_key}/validate', [AiProviderKeyController::class, 'validateKey'])->name('validate');
            });

            Route::get('/{ai_bot}', [AiBotController::class, 'show'])->name('show');
            Route::get('/{ai_bot}/edit', [AiBotController::class, 'edit'])->name('edit');
            Route::put('/{ai_bot}', [AiBotController::class, 'update'])->name('update');
            Route::delete('/{ai_bot}', [AiBotController::class, 'destroy'])->name('destroy');
            Route::patch('/{ai_bot}/toggle-default', [AiBotController::class, 'toggleDefault'])->name('toggle-default');
            Route::get('/{ai_bot}/usage', [AiBotController::class, 'usage'])->name('usage');

            Route::prefix('{ai_bot}/business-info')->name('business-info.')->group(function () {
                Route::get('/', [AiBusinessInfoController::class, 'index'])->name('index');
                Route::post('/', [AiBusinessInfoController::class, 'store'])->name('store');
                Route::put('/{business_info}', [AiBusinessInfoController::class, 'update'])->name('update');
                Route::delete('/{business_info}', [AiBusinessInfoController::class, 'destroy'])->name('destroy');
                Route::post('/upload', [AiBusinessInfoController::class, 'upload'])->name('upload');
            });
        });

        Route::prefix('webhooks')->name('webhooks.')->group(function () {
            Route::get('/', [WebhookSubscriptionController::class, 'index'])->name('index');
            Route::post('/', [WebhookSubscriptionController::class, 'store'])->name('store');
            Route::post('/bulk-destroy', [WebhookSubscriptionController::class, 'bulkDestroy'])->name('bulk-destroy');
            Route::post('/test-url', [WebhookSubscriptionController::class, 'testUrl'])->name('test-url');
            Route::put('/{webhookSubscription}', [WebhookSubscriptionController::class, 'update'])->name('update');
            Route::delete('/{webhookSubscription}', [WebhookSubscriptionController::class, 'destroy'])->name('destroy');
            Route::post('/{webhookSubscription}/toggle', [WebhookSubscriptionController::class, 'toggleStatus'])->name('toggle');
            Route::post('/{webhookSubscription}/regenerate-secret', [WebhookSubscriptionController::class, 'regenerateSecret'])->name('regenerate-secret');
            Route::post('/{webhookSubscription}/test', [WebhookSubscriptionController::class, 'testDelivery'])->name('test');

            Route::get('/logs', [WebhookDeliveryController::class, 'index'])->name('logs');
            Route::get('/logs/{webhookDelivery}', [WebhookDeliveryController::class, 'show'])->name('logs.detail');
            Route::post('/logs/{webhookDelivery}/retry', [WebhookDeliveryController::class, 'retry'])->name('logs.retry');
            Route::delete('/logs/{webhookDelivery}', [WebhookDeliveryController::class, 'destroy'])->name('logs.destroy');
        });
    });

    Route::middleware('team.permission:commerce_read')->prefix('commerce')->name('commerce.')->group(function () {
        Route::get('/', [CommerceController::class, 'index'])->name('index');
        Route::get('/catalog', [CommerceController::class, 'catalogList'])->name('catalog');
        Route::get('/products', [CommerceController::class, 'settings'])->name('products');
        Route::get('/product-detail', [CommerceController::class, 'productDetail'])->name('product-detail');
        Route::get('/orders', [CommerceController::class, 'orders'])->name('orders');
        Route::get('/orders/{uuid}', [CommerceController::class, 'orderDetail'])->name('orders.detail');
        Route::patch('/orders/{uuid}/status', [CommerceController::class, 'updateOrderStatus'])->name('orders.status');
        Route::get('/settings', [CommerceController::class, 'settings'])->name('settings');
        Route::post('/settings', [CommerceController::class, 'saveConfig'])->name('settings.save');
        Route::post('/payments', [CommerceController::class, 'createPayment'])->name('payments.create');
    });

    Route::middleware('team.permission:integration_read')->group(function () {
        Route::prefix('integration')->name('integration.')->group(function () {
            // Shopify
            Route::get('/', [ShopifyController::class, 'index'])->name('index');
            Route::get('/shopify/scopes', [ShopifyController::class, 'scopes'])->name('shopify.scopes');
            Route::post('/shopify/domain', [ShopifyController::class, 'storeDomain'])->name('shopify.domain.store');
            Route::get('/shopify/domain', [ShopifyController::class, 'getDomain'])->name('shopify.domain.get');
            Route::post('/shopify/scopes', [ShopifyController::class, 'saveScopes'])->name('shopify.scopes.save');
            Route::delete('/shopify/scopes', [ShopifyController::class, 'removeScope'])->name('shopify.scopes.remove');
            Route::get('/shopify/scopes/data', [ShopifyController::class, 'getScopes'])->name('shopify.scopes.get');
            Route::get('/shopify/data', [ShopifyController::class, 'getSendData'])->name('shopify.data');
            Route::get('/shopify/maillists', [ShopifyController::class, 'getMailLists'])->name('shopify.maillists');

            // Calendly
            Route::get('/calendly', [CalendlyController::class, 'index'])->name('calendly');
            Route::get('/calendly/connected', [CalendlyController::class, 'index'])->name('calendly.connected');
            Route::get('/calendly/events', [CalendlyController::class, 'index'])->name('calendly.events');
            Route::post('/calendly/toggle', [CalendlyController::class, 'toggle'])->name('calendly.toggle');
            Route::put('/calendly/update', [CalendlyController::class, 'update'])->name('calendly.update');
            Route::post('/calendly/test', [CalendlyController::class, 'test'])->name('calendly.test');
            Route::post('/calendly/sync', [CalendlyController::class, 'syncEvents'])->name('calendly.sync');
            Route::delete('/calendly/events/{event}', [CalendlyController::class, 'destroyEvent'])->name('calendly.events.destroy');
            Route::post('/calendly/message-logs/{messageLog}/resend', [CalendlyController::class, 'resendMessageLog'])->name('calendly.message-logs.resend');

            // Google Calendar / Meet
            Route::get('/google-calendar', [GoogleCalendarController::class, 'index'])->name('google-calendar');
            Route::post('/google-calendar/toggle', [GoogleCalendarController::class, 'toggle'])->name('google-calendar.toggle');
            Route::put('/google-calendar/update', [GoogleCalendarController::class, 'update'])->name('google-calendar.update');
            Route::get('/google-calendar/oauth', [GoogleCalendarController::class, 'oauthRedirect'])->name('google-calendar.oauth');
            Route::get('/google-calendar/oauth/callback', [GoogleCalendarController::class, 'oauthCallback'])->name('google-calendar.oauth.callback');
            Route::post('/google-calendar/disconnect', [GoogleCalendarController::class, 'disconnect'])->name('google-calendar.disconnect');

            Route::post('/google-calendar/test', [GoogleCalendarController::class, 'test'])->name('google-calendar.test');
            Route::post('/google-calendar/sync', [GoogleCalendarController::class, 'syncEvents'])->name('google-calendar.sync');
            Route::delete('/google-calendar/events/{event}', [GoogleCalendarController::class, 'destroyEvent'])->name('google-calendar.events.destroy');
            Route::post('/google-calendar/message-logs/{messageLog}/resend', [GoogleCalendarController::class, 'resendMessageLog'])->name('google-calendar.message-logs.resend');
            Route::post('/google-calendar/create-meeting', [GoogleCalendarController::class, 'createMeeting'])->name('google-calendar.create-meeting');
            Route::put('/google-calendar/booking-availability', [GoogleCalendarController::class, 'updateBookingAvailability'])->name('google-calendar.booking-availability');
            Route::post('/google-calendar/booking-links', [GoogleCalendarController::class, 'storeBookingLink'])->name('google-calendar.booking.store');
            Route::delete('/google-calendar/booking-links/{id}', [GoogleCalendarController::class, 'deleteBookingLink'])->name('google-calendar.booking.delete');

            // WooCommerce
            Route::get('/woocommerce', [WooCommerceController::class, 'index'])->name('woocommerce');
            Route::post('/woocommerce', [WooCommerceController::class, 'store'])->name('woocommerce.store');
            Route::delete('/woocommerce/{wooCommerceStore}', [WooCommerceController::class, 'destroy'])->name('woocommerce.destroy');

            // Website tracking
            Route::get('/websites', [WebsiteTrackingController::class, 'index'])->name('websites');
            Route::post('/websites', [WebsiteTrackingController::class, 'store'])->name('websites.store');
        });

        // Legacy Google OAuth redirect URI path (Google Cloud Console)
        Route::get('/thirdpartyintegration/google-calendar/oauth/callback', [GoogleCalendarController::class, 'oauthCallback'])
            ->name('google-calendar.oauth.callback.legacy');
    });

    Route::middleware('team.permission:form_builder_read')->prefix('form-builder')->name('form-builder.')->group(function () {
        Route::get('/', [FormBuilderController::class, 'index'])->name('index');
        Route::get('/create', [FormBuilderController::class, 'create'])->name('create');
        Route::post('/', [FormBuilderController::class, 'store'])->name('store');
        Route::get('/{form}/edit', [FormBuilderController::class, 'edit'])->name('edit');
        Route::get('/{form}/statistics', [FormBuilderController::class, 'statistics'])->name('statistics');
        Route::get('/{form}/statistics/detail', [FormBuilderController::class, 'statisticsDetail'])->name('statistics.detail');
        Route::get('/{form}/statistics/export', [FormBuilderController::class, 'exportSubmissions'])->name('statistics.export');
        Route::put('/{form}', [FormBuilderController::class, 'update'])->name('update');
        Route::delete('/{form}', [FormBuilderController::class, 'destroy'])->name('destroy');
        Route::post('/{form}/toggle', [FormBuilderController::class, 'toggleStatus'])->name('toggle');
        Route::post('/upload-logo', [FormBuilderController::class, 'uploadLogo'])->name('upload-logo');
        Route::get('/logos/{path}', [FormBuilderController::class, 'showLogo'])
            ->where('path', '.*')
            ->name('logos.show');

        // API endpoints (AJAX)
        Route::prefix('api')->name('api.')->group(function () {
            Route::get('/list', [FormApiController::class, 'index'])->name('list');
            Route::post('/bulk-destroy', [FormApiController::class, 'bulkDestroy'])->name('bulk-destroy');
            Route::get('/{form}/stats', [FormApiController::class, 'stats'])->name('stats');
        });
    });

    Route::middleware('team.permission:inbox_read')->prefix('inbox')->name('inbox.')->group(function () {
        Route::get('/', [InboxController::class, 'index'])->name('index');
        Route::get('/media/{path}', [InboxController::class, 'showMedia'])
            ->where('path', '.*')
            ->name('media.show');
        Route::redirect('/compose', '/inbox')->name('compose');

        Route::prefix('api')->name('api.')->group(function () {
            Route::get('/threads', [InboxController::class, 'threads'])->name('threads');
            Route::get('/unread-count', [InboxController::class, 'unreadCount'])->name('unread-count');
            Route::post('/device-token', [DeviceTokenController::class, 'store'])->name('device-token.store');
            Route::delete('/device-token', [DeviceTokenController::class, 'destroy'])->name('device-token.destroy');
            Route::get('/templates', [InboxController::class, 'templates'])->name('templates');
            Route::get('/interactive-messages', [InboxController::class, 'interactiveMessages'])->name('interactive-messages');
            Route::post('/contacts', [InboxController::class, 'storeContact'])->name('contacts.store');
            Route::get('/export', [InboxController::class, 'exportAll'])->name('export-all');
            Route::post('/response-type/all', [InboxController::class, 'toggleAllResponseType'])->name('response-type-all');
            Route::get('/conversations/{conversation}/export', [InboxController::class, 'exportConversation'])->name('export');
            Route::post('/conversations/{conversation}/response-type', [InboxController::class, 'toggleResponseType'])->name('response-type');
            Route::get('/conversations/{conversation}/messages', [InboxController::class, 'messages'])->name('messages');
            Route::get('/conversations/{conversation}/window', [InboxController::class, 'windowStatus'])->name('window');
            Route::post('/conversations/{conversation}/messages', [InboxController::class, 'sendMessage'])->name('send');
            Route::post('/conversations/{conversation}/media', [InboxController::class, 'sendMedia'])->name('send-media');
            Route::post('/conversations/{conversation}/templates', [InboxController::class, 'sendTemplate'])->name('send-template');
            Route::post('/conversations/{conversation}/location', [InboxController::class, 'sendLocation'])->name('send-location');
            Route::post('/conversations/{conversation}/sticker', [InboxController::class, 'sendSticker'])->name('send-sticker');
            Route::post('/conversations/{conversation}/contact', [InboxController::class, 'sendContact'])->name('send-contact');
            Route::post('/conversations/{conversation}/flow', [InboxController::class, 'sendFlow'])->name('send-flow');
            Route::post('/conversations/{conversation}/interactive', [InboxController::class, 'sendInteractive'])->name('send-interactive');
            Route::post('/conversations/{conversation}/interactive/compose', [InboxController::class, 'sendInteractiveComposer'])->name('send-interactive-compose');
            Route::post('/conversations/{conversation}/payment', [InboxController::class, 'requestPayment'])->name('request-payment');
            Route::post('/conversations/{conversation}/opt-in', [InboxController::class, 'resendOptIn'])->name('resend-opt-in');
            Route::post('/conversations/{conversation}/read', [InboxController::class, 'markRead'])->name('read');
            Route::post('/conversations/{conversation}/assign', [InboxController::class, 'assign'])->name('assign');
            Route::delete('/conversations/{conversation}', [InboxController::class, 'destroy'])->name('destroy');
            Route::post('/mark-all-read', [InboxController::class, 'markAllRead'])->name('mark-all-read');
        });

        Route::get('/modals/ask-for-address', fn () => redirect()->route('inbox.index', ['modal' => 'ask-for-address']))
            ->name('modals.ask-for-address');
        Route::get('/modals/send-contact', fn () => redirect()->route('inbox.index', ['modal' => 'send-contact']))
            ->name('modals.send-contact');
        Route::get('/empty', function (Request $request, InboxService $inboxService) {
            return view('inbox.empty', $inboxService->indexPayload($request));
        })->name('empty');
        Route::get('/{conversation}', [InboxController::class, 'show'])->name('show');
    });

    Route::middleware('team.permission:template_read')->prefix('templates')->name('templates.')->group(function () {
        Route::get('/media/{path}', [TemplateBuilderController::class, 'showMedia'])
            ->where('path', '.*')
            ->name('media.show');

        Route::get('/', [TemplateController::class, 'index'])->name('index');
        Route::get('/preview', [TemplateController::class, 'index'])->name('preview');
        Route::post('/{template}/duplicate', [TemplateController::class, 'duplicate'])->middleware('team.permission:template_write')->name('duplicate');
        Route::delete('/{template}', [TemplateController::class, 'destroy'])->middleware('team.permission:template_write')->name('destroy');
        Route::post('/bulk-destroy', [TemplateController::class, 'bulkDestroy'])->middleware('team.permission:template_write')->name('bulk-destroy');
        Route::post('/ai/suggest', [TemplateAiController::class, 'suggestBodies'])->middleware('team.permission:template_write')->name('ai.suggest');
        Route::get('/variables/chatbot', [TemplateVariableController::class, 'chatbot'])->name('variables.chatbot');
        Route::get('/variables', [TemplateVariableController::class, 'index'])->name('variables');
        Route::get('/variables/create', [TemplateVariableController::class, 'create'])->middleware('team.permission:template_write')->name('variables.create');
        Route::post('/variables', [TemplateVariableController::class, 'store'])->middleware('team.permission:template_write')->name('variables.store');
        Route::get('/variables/{variable}/edit', [TemplateVariableController::class, 'edit'])->middleware('team.permission:template_write')->name('variables.edit');
        Route::put('/variables/{variable}', [TemplateVariableController::class, 'update'])->middleware('team.permission:template_write')->name('variables.update');
        Route::post('/variables/bulk-destroy', [TemplateVariableController::class, 'bulkDestroy'])->middleware('team.permission:template_write')->name('variables.bulk-destroy');
        Route::delete('/variables/{variable}', [TemplateVariableController::class, 'destroy'])->middleware('team.permission:template_write')->name('variables.destroy');
        Route::get('/variables/samples', fn () => view('templates.variables-samples'))->name('variables.samples');

        Route::prefix('api')->name('api.')->group(function () {
            Route::get('/list', [TemplateApiController::class, 'index'])->name('list');
            Route::get('/statuses', [TemplateApiController::class, 'statuses'])->name('statuses');
            Route::post('/refresh', [TemplateApiController::class, 'refresh'])->middleware('team.permission:template_write')->name('refresh');
            Route::get('/preview/{code}', [TemplateApiController::class, 'preview'])->name('preview');
            Route::get('/variables', [TemplateApiController::class, 'variables'])->name('variables');
        });

        Route::get('/free/create', [InteractiveMessageController::class, 'create'])->middleware('team.permission:template_write')->name('free.create');
        Route::post('/free', [InteractiveMessageController::class, 'store'])->middleware('team.permission:template_write')->name('free.store');
        Route::get('/free/{interactiveMessage}/edit', [InteractiveMessageController::class, 'edit'])->middleware('team.permission:template_write')->name('free.edit');
        Route::put('/free/{interactiveMessage}', [InteractiveMessageController::class, 'update'])->middleware('team.permission:template_write')->name('free.update');
        Route::delete('/free/{interactiveMessage}', [InteractiveMessageController::class, 'destroy'])->middleware('team.permission:template_write')->name('free.destroy');
        Route::get('/free/{interactiveMessage}/preview', [InteractiveMessageController::class, 'preview'])->name('free.preview');

        Route::get('/builder', [TemplateBuilderController::class, 'create'])->middleware('team.permission:template_write')->name('builder.create');
        Route::prefix('builder/{template}')->middleware('team.permission:template_write')->group(function () {
            Route::get('/header', [TemplateBuilderController::class, 'header'])->name('builder.header');
            Route::post('/header', [TemplateBuilderController::class, 'saveHeader'])->name('builder.header.save');
            Route::post('/header/media', [TemplateBuilderController::class, 'uploadHeaderMedia'])->name('builder.header.media');
            Route::get('/body', [TemplateBuilderController::class, 'body'])->name('builder.body');
            Route::post('/body', [TemplateBuilderController::class, 'saveBody'])->name('builder.body.save');
            Route::get('/body-media', fn (Template $template) => redirect()->route('templates.builder.body', ['template' => $template, 'modal' => 'add-variable']))->name('builder.body-media');
            Route::get('/footer', [TemplateBuilderController::class, 'footer'])->name('builder.footer');
            Route::post('/footer', [TemplateBuilderController::class, 'saveFooter'])->name('builder.footer.save');
            Route::get('/buttons', [TemplateBuilderController::class, 'buttons'])->name('builder.buttons');
            Route::post('/buttons', [TemplateBuilderController::class, 'saveButtons'])->name('builder.buttons.save');
            Route::get('/auth', [TemplateBuilderController::class, 'auth'])->name('builder.auth');
            Route::post('/auth', [TemplateBuilderController::class, 'saveAuth'])->name('builder.auth.save');
            Route::get('/lto', [TemplateBuilderController::class, 'lto'])->name('builder.lto');
            Route::post('/lto', [TemplateBuilderController::class, 'saveLto'])->name('builder.lto.save');
            Route::get('/carousel', [TemplateBuilderController::class, 'carousel'])->name('builder.carousel');
            Route::post('/carousel', [TemplateBuilderController::class, 'saveCarousel'])->name('builder.carousel.save');
            Route::post('/carousel/media', [TemplateBuilderController::class, 'uploadCarouselMedia'])->name('builder.carousel.media');
            Route::get('/submit', [TemplateBuilderController::class, 'submit'])->name('builder.submit');
            Route::post('/submit', [TemplateBuilderController::class, 'saveSubmit'])->name('builder.submit.save');
        });
    });

    require __DIR__.'/features.php';

    Route::middleware('team.owner')->prefix('my-team')->name('my-team.')->group(function () {
        Route::get('/', [TeamController::class, 'index'])->name('index');
        Route::get('/settings', [OwnerTeamSettingsController::class, 'edit'])->name('settings');
        Route::patch('/settings/auto', [OwnerTeamSettingsController::class, 'update'])->name('settings.update');
        Route::get('/create', [TeamController::class, 'create'])->name('create');
        Route::post('/', [TeamController::class, 'store'])->name('store');
        Route::get('/{teamMember}/edit', [TeamController::class, 'edit'])->name('edit');
        Route::put('/{teamMember}', [TeamController::class, 'update'])->name('update');
        Route::delete('/{teamMember}', [TeamController::class, 'destroy'])->name('destroy');
        Route::post('/{teamMember}/status', [TeamController::class, 'toggleStatus'])->name('status');
        Route::get('/{teamMember}/roles', [TeamController::class, 'roles'])->name('roles');
        Route::put('/{teamMember}/roles', [TeamController::class, 'updateRoles'])->name('roles.update');
        Route::post('/{teamMember}/login-as', [TeamController::class, 'loginAs'])->name('login-as');
        Route::post('/{teamMember}/resend-invite', [TeamController::class, 'resendInvite'])->name('resend-invite');
    });

    Route::middleware('team.manager')->prefix('manager')->name('manager.')->group(function () {
        Route::prefix('team')->name('team.')->group(function () {
            Route::get('/', [ManagerTeamController::class, 'index'])->name('index');
            Route::get('/create', [ManagerTeamController::class, 'create'])->name('create');
            Route::post('/', [ManagerTeamController::class, 'store'])->name('store');
            Route::get('/import', [TeamImportController::class, 'form'])->name('import');
            Route::post('/import', [TeamImportController::class, 'store'])->name('import.store');
            Route::get('/import/sample', [TeamImportController::class, 'sample'])->name('import.sample');
            Route::get('/{teamMember}/edit', [ManagerTeamController::class, 'edit'])->name('edit');
            Route::put('/{teamMember}', [ManagerTeamController::class, 'update'])->name('update');
            Route::delete('/{teamMember}', [ManagerTeamController::class, 'destroy'])->name('destroy');
            Route::post('/{teamMember}/status', [ManagerTeamController::class, 'toggleStatus'])->name('status');
            Route::get('/{teamMember}/roles', [ManagerTeamController::class, 'roles'])->name('roles');
            Route::put('/{teamMember}/roles', [ManagerTeamController::class, 'updateRoles'])->name('roles.update');
            Route::post('/{teamMember}/login-as', [ManagerTeamController::class, 'loginAs'])->name('login-as');
            Route::post('/{teamMember}/resend-invite', [ManagerTeamController::class, 'resendInvite'])->name('resend-invite');
        });

        Route::get('/settings', [ManagerSettingsController::class, 'edit'])->name('settings');
        Route::patch('/settings/auto', [ManagerSettingsController::class, 'update'])->name('settings.update');
    });

    // Accessible while impersonating a member (must not require manager middleware).
    Route::post('/team/impersonation/stop', [TeamImpersonationController::class, 'stop'])
        ->middleware('auth:team')
        ->name('team.impersonation.stop');
    // Legacy alias used by older manager UI links.
    Route::post('/manager/back-to-me', [TeamImpersonationController::class, 'stop'])
        ->middleware('auth:team')
        ->name('manager.back-to-me');
});
