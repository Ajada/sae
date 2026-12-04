<?php

use Illuminate\Http\Request;
use App\Http\Controllers\Api\ApiClientController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ContactListController;
use App\Http\Controllers\Api\DeliveryProviderController;
use App\Http\Controllers\Api\IntegrationMessageController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MessageScheduleController;
use App\Http\Controllers\Api\MessageTemplateController;
use App\Http\Controllers\Api\PublicReminderActionController;
use App\Http\Controllers\Api\ReminderDueDateController;
use App\Http\Controllers\Api\ReminderItemController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ManagedCompanyController;
use App\Http\Controllers\Api\CompanyTeamController;
use App\Http\Controllers\Api\TeamImportController;
use App\Http\Controllers\Api\AsoOperationsController;
use App\Http\Controllers\Api\AsoSpreadsheetImportController;
use App\Http\Controllers\Api\AsoS2220DataController;
use App\Http\Controllers\Api\EsocialReferenceController;
use App\Http\Controllers\Api\EsocialEventController;
use App\Http\Controllers\Api\AsoCancellationController;
use App\Http\Controllers\Api\HomologationReadinessController;
use App\Http\Controllers\Api\DigitalCertificateController;
use App\Http\Controllers\Api\TransmissionAuthorizationController;
use App\Models\Employee;
use App\Models\EmploymentLink;

// Route::get('/user', function (Request $request) {
//     return $request->user();
// })->middleware('auth:sanctum');

Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::middleware(['auth:sanctum', 'company.context'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::get('/health', function () {
            return response()->json([
                'message' => 'X Flow API online',
                'company_id' => app('company.id'),
            ]);
        });

        Route::apiResource('contacts', ContactController::class);
        Route::apiResource('contact-lists', ContactListController::class);

        Route::apiResource('delivery-providers', DeliveryProviderController::class);
        Route::post(
            '/delivery-providers/{delivery_provider}/test',
            [DeliveryProviderController::class, 'test']
        );

        Route::apiResource('message-templates', MessageTemplateController::class);

        Route::post(
            '/message-templates/{message_template}/preview',
            [MessageTemplateController::class, 'preview']
        );

        Route::apiResource('messages', MessageController::class)
            ->only(['index', 'store', 'show', 'destroy']);

        Route::apiResource('reminder-items', ReminderItemController::class);

        Route::post(
            '/reminder-due-dates/{reminder_due_date}/resolve',
            [ReminderDueDateController::class, 'resolve']
        );

        Route::post(
            '/reminder-due-dates/{reminder_due_date}/renew',
            [ReminderDueDateController::class, 'renew']
        );

        Route::apiResource('api-clients', ApiClientController::class);

        Route::post(
            '/api-clients/{api_client}/regenerate',
            [ApiClientController::class, 'regenerate']
        );

        Route::apiResource('message-schedules', MessageScheduleController::class);

        Route::apiResource('managed-companies', ManagedCompanyController::class);

        Route::get('/team-members', [CompanyTeamController::class, 'indexFlat']);
        Route::post('/team-members', [CompanyTeamController::class, 'storeFlat']);
        Route::post('/team-members/{employee}/links', [CompanyTeamController::class, 'addLinkFlat']);
        Route::patch('/employment-links/{employmentLink}', [CompanyTeamController::class, 'updateLinkFlat']);
        Route::put('/employment-links/{employmentLink}', [CompanyTeamController::class, 'updateLinkFlat']);

        Route::post('/managed-companies/{managedCompany}/team-imports', [TeamImportController::class, 'upload']);
        Route::post('/managed-companies/{managedCompany}/team-imports/{teamImportBatch}/preview', [TeamImportController::class, 'preview']);
        Route::post('/managed-companies/{managedCompany}/team-imports/{teamImportBatch}/commit', [TeamImportController::class, 'commit']);

        Route::get('/aso-monitoring', [AsoOperationsController::class, 'report']);
        Route::get('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos', [AsoOperationsController::class, 'index']);
        Route::post('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos', [AsoOperationsController::class, 'store']);
        // PR 7: cancelamento LÓGICO de ASO (sem exclusão física) e histórico de cancelamentos.
        Route::get('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/cancelled',
            [AsoCancellationController::class, 'index']);
        Route::post('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/cancel',
            [AsoCancellationController::class, 'cancel'])->withTrashed()->middleware('throttle:20,1');

        // S-2220 (PR 2): dados complementares do ASO e prontidão. Sem transmissão.
        Route::get('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220',
            [AsoS2220DataController::class, 'show']);
        Route::put('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220',
            [AsoS2220DataController::class, 'update']);
        // PR 4: conferência local da assinatura (sem transmissão; não retorna o XML).
        Route::post('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220/signature-check',
            [AsoS2220DataController::class, 'signatureCheck'])->middleware('throttle:20,1');
        // PR 5: acompanhamento do evento (preparação e SIMULAÇÃO). Não há rota de transmissão real.
        Route::get('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220/events',
            [EsocialEventController::class, 'index']);
        Route::post('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220/events/prepare',
            [EsocialEventController::class, 'prepare'])->middleware('throttle:20,1');
        Route::post('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220/events/{event}/simulate',
            [EsocialEventController::class, 'simulate'])->middleware('throttle:30,1');
        Route::post('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220/events/{event}/replace',
            [EsocialEventController::class, 'replace'])->middleware('throttle:10,1');
        Route::post('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220/events/{event}/simulate-query',
            [EsocialEventController::class, 'simulateQuery'])->middleware('throttle:30,1');
        // PR 7: conferência pré-envio e ação de envio controlada (execução real BLOQUEADA nesta versão).
        Route::get('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220/events/{event}/transmission-check',
            [EsocialEventController::class, 'transmissionCheck'])->middleware('throttle:30,1');
        Route::post('/managed-companies/{managedCompany}/employment-links/{employmentLink}/asos/{aso}/s2220/events/{event}/transmit',
            [EsocialEventController::class, 'transmit'])->middleware('throttle:10,1');
        // PR 8: diagnóstico de prontidão para homologação (somente leitura) e declarações S-1000/S-2200 (não verificadas).
        Route::get('/managed-companies/{managedCompany}/esocial/homologation-readiness', [HomologationReadinessController::class, 'show'])
            ->middleware('throttle:20,1');
        Route::post('/managed-companies/{managedCompany}/esocial/homologation-declarations', [HomologationReadinessController::class, 'declare'])
            ->middleware('throttle:10,1');
        Route::post('/managed-companies/{managedCompany}/esocial/homologation-declarations/{declaration}/withdraw', [HomologationReadinessController::class, 'withdraw'])
            ->middleware('throttle:10,1');
        Route::get('/esocial/procedures', [EsocialReferenceController::class, 'procedures']);
        Route::get('/esocial/worker-categories', [EsocialReferenceController::class, 'workerCategories']);

        // PR 3: certificados digitais e autorizações de transmissão (sem assinatura/transmissão).
        Route::get('/certificates', [DigitalCertificateController::class, 'index']);
        Route::post('/certificates', [DigitalCertificateController::class, 'store']);
        Route::get('/certificates/{certificate}', [DigitalCertificateController::class, 'show']);
        Route::post('/certificates/{certificate}/replace', [DigitalCertificateController::class, 'replace']);
        Route::post('/certificates/{certificate}/revoke', [DigitalCertificateController::class, 'revoke']);
        Route::get('/transmission-authorizations', [TransmissionAuthorizationController::class, 'index']);
        Route::post('/transmission-authorizations', [TransmissionAuthorizationController::class, 'store']);
        Route::post('/transmission-authorizations/{authorization}/validate', [TransmissionAuthorizationController::class, 'validateAuthorization']);
        Route::post('/transmission-authorizations/{authorization}/revoke', [TransmissionAuthorizationController::class, 'revoke']);
        Route::get('/transmission-credentials/overview', [TransmissionAuthorizationController::class, 'overview']);
        Route::post(
            '/managed-companies/{managed_company}/team-imports/{team_import_batch}/corrections',
            [TeamImportController::class, 'corrections']
        );

        Route::post('/managed-companies/{managedCompany}/team-imports/{teamImportBatch}/asos/preview',
            [AsoSpreadsheetImportController::class, 'preview']);
        Route::post('/managed-companies/{managedCompany}/team-imports/{teamImportBatch}/asos/commit',
            [AsoSpreadsheetImportController::class, 'commit']);

    });

    // resolve por e-mail
    Route::post(
        '/public/reminder-due-dates/resolve-token',
        [PublicReminderActionController::class, 'resolveByToken']
    );

    Route::middleware(['api.client'])->group(function () {
        Route::post('/integrations/messages', [IntegrationMessageController::class, 'store']);

        Route::get('/integrations/messages/{message}', [IntegrationMessageController::class, 'show']);

        Route::get(
            '/integrations/messages/status/by-idempotency-key',
            [IntegrationMessageController::class, 'statusByIdempotencyKey']
        );
    });

});
