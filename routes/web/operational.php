<?php

use App\Http\Controllers\Auth\VenueSelectorController;
use App\Http\Controllers\Delivery\DashboardController as DeliveryDashboardController;
use App\Http\Controllers\Delivery\FeeZoneController as DeliveryFeeZoneController;
use App\Http\Controllers\DirectPrint\DashboardController as DirectPrintDashboardController;
use App\Http\Controllers\DirectWaiter\DashboardController as DirectWaiterDashboardController;
use App\Http\Controllers\Finance\DashboardController as FinanceDashboardController;
use App\Http\Controllers\FiscalNote\DashboardController as FiscalNoteDashboardController;
use App\Http\Controllers\FiscalNote\NotaDocumentoController;
use App\Http\Controllers\FiscalNote\NotasController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\Kitchen\KdsController;
use App\Http\Controllers\Menu\CategoryController;
use App\Http\Controllers\Menu\ComboController;
use App\Http\Controllers\Menu\MenuPreviewController;
use App\Http\Controllers\Menu\ModifierGroupController;
use App\Http\Controllers\Menu\ModifierOptionController;
use App\Http\Controllers\Menu\ProductController;
use App\Http\Controllers\Menu\ProductVariationController;
use App\Http\Controllers\NoVenueController;
use App\Http\Controllers\Orders\AttendanceController;
use App\Http\Controllers\Orders\AttendanceCorrectionController;
use App\Http\Controllers\Orders\AttendanceSearchController;
use App\Http\Controllers\Orders\AttendantNeighborhoodController;
use App\Http\Controllers\Orders\AttendantServiceLocationController;
use App\Http\Controllers\Orders\OrderController;
use App\Http\Controllers\Orders\OrderItemController;
use App\Http\Controllers\Orders\ServiceRequestController;
use App\Http\Controllers\Orders\VenueCustomerLookupController;
use App\Http\Controllers\Payment\PaymentController;
use App\Http\Controllers\Production\DashboardController as ProductionDashboardController;
use App\Http\Controllers\Settings\AttendanceChannelController;
use App\Http\Controllers\Settings\DailySummaryController;
use App\Http\Controllers\Settings\DashboardController;
use App\Http\Controllers\Settings\KitchenStationController;
use App\Http\Controllers\Settings\PreparationStatusController;
use App\Http\Controllers\Settings\ServiceLocationController;
use App\Http\Controllers\Settings\SubscriptionBillingAddressController;
use App\Http\Controllers\Settings\SubscriptionController;
use App\Http\Controllers\Settings\SubscriptionInvoiceController;
use App\Http\Controllers\Settings\SubscriptionPaymentMethodController;
use App\Http\Controllers\Settings\SubscriptionUsageController;
use App\Http\Controllers\Settings\TabController;
use App\Http\Controllers\Settings\UserController;
use App\Http\Controllers\Settings\VenueController;
use App\Http\Controllers\Settings\VenueFiscalCatalogController;
use App\Http\Controllers\Settings\VenueFiscalController;
use App\Http\Controllers\Settings\VenuePlanChangeRequestController;
use App\Http\Controllers\Settings\VenueSettingsController;
use App\Http\Controllers\Settings\WaiterCallPhraseController;
use App\Http\Controllers\Support\SupportDashboardController;
use App\Http\Controllers\Support\TicketController;
use App\Http\Controllers\Support\TicketMessageController;
use App\Http\Controllers\Support\TicketRatingController;
use App\Http\Controllers\Support\TutorialController;
use App\Http\Controllers\VoiceCommand\DashboardController as VoiceCommandDashboardController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Venue selector — auth required, no tenant context yet
Route::middleware(['auth:sanctum', config('jetstream.auth_session'), 'verified'])
    ->post('/account/venue/{id}', [VenueSelectorController::class, 'store'])
    ->name('venue.select');

// No-venue fallback — auth required, no tenant context
Route::middleware(['auth:sanctum', config('jetstream.auth_session'), 'verified'])
    ->prefix('no-venue')->name('no-venue.')->group(function () {
        Route::get('/', [NoVenueController::class, 'index'])->name('index');
        Route::post('/', [NoVenueController::class, 'store'])->name('store');
    });

// Invitations — public show (redirects to login if unauthenticated), accept requires auth
Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
Route::middleware(['auth:sanctum', config('jetstream.auth_session'), 'verified'])
    ->post('/invitations/{token}/accept', [InvitationController::class, 'accept'])
    ->name('invitations.accept');

// Operational routes — auth + tenant context required
Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    'tenant',
])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard')->middleware('module:menu');
    Route::get('/dashboard/daily-summary', [DailySummaryController::class, 'index'])->name('dashboard.daily-summary')->middleware(['module:menu', 'role:owner,general_manager']);

    // Menu — edit routes restricted to managers; products page accessible by all
    Route::prefix('menu')->name('menu.')->middleware(['module:menu', 'role:owner,general_manager'])->group(function () {
        Route::get('/', [CategoryController::class, 'index'])->name('index');
        Route::get('/preview/customer', [MenuPreviewController::class, 'customer'])->name('preview.customer');
        Route::get('/preview/customer/delivery', [MenuPreviewController::class, 'customerDelivery'])->name('preview.customer.delivery');
        Route::get('/preview/attendant', [MenuPreviewController::class, 'attendant'])->name('preview.attendant');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');
        Route::post('/categories/reorder', [CategoryController::class, 'reorder'])->name('categories.reorder');

        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::post('/products/reorder', [ProductController::class, 'reorder'])->name('products.reorder');
        Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
        Route::post('/products/{product}/toggle', [ProductController::class, 'toggleActive'])->name('products.toggle');
        Route::post('/products/{product}/toggle-delivery', [ProductController::class, 'toggleDelivery'])->name('products.toggle-delivery');
        Route::put('/products/{product}/modifier-groups', [ProductController::class, 'syncModifierGroups'])->name('products.modifier-groups.sync');

        // Product variations (nested under products)
        Route::post('/products/{product}/variations', [ProductVariationController::class, 'store'])->name('products.variations.store');
        Route::put('/products/{product}/variations/{variation}', [ProductVariationController::class, 'update'])->name('products.variations.update');
        Route::delete('/products/{product}/variations/{variation}', [ProductVariationController::class, 'destroy'])->name('products.variations.destroy');

        // Modifier groups and options
        Route::get('/modifier-groups', [ModifierGroupController::class, 'index'])->name('modifier-groups.index');
        Route::post('/modifier-groups', [ModifierGroupController::class, 'store'])->name('modifier-groups.store');
        Route::put('/modifier-groups/{modifierGroup}', [ModifierGroupController::class, 'update'])->name('modifier-groups.update');
        Route::delete('/modifier-groups/{modifierGroup}', [ModifierGroupController::class, 'destroy'])->name('modifier-groups.destroy');
        Route::post('/modifier-groups/{modifierGroup}/options', [ModifierOptionController::class, 'store'])->name('modifier-groups.options.store');
        Route::put('/modifier-groups/{modifierGroup}/options/{option}', [ModifierOptionController::class, 'update'])->name('modifier-groups.options.update');
        Route::delete('/modifier-groups/{modifierGroup}/options/{option}', [ModifierOptionController::class, 'destroy'])->name('modifier-groups.options.destroy');

        // Combos
        Route::get('/combos', [ComboController::class, 'index'])->name('combos.index');
        Route::post('/combos', [ComboController::class, 'store'])->name('combos.store');
        Route::put('/combos/{combo}', [ComboController::class, 'update'])->name('combos.update');
        Route::post('/combos/{combo}/toggle', [ComboController::class, 'toggleActive'])->name('combos.toggle');
        Route::delete('/combos/{combo}', [ComboController::class, 'destroy'])->name('combos.destroy');
    });

    // Attendances
    Route::prefix('attendances')->name('attendances.')->middleware('module:menu')->group(function () {
        Route::get('/', [AttendanceController::class, 'index'])->name('index');
        Route::get('/search', [AttendanceSearchController::class, 'index'])->name('search');
        Route::put('/search/orders/{order}/deliver', [AttendanceSearchController::class, 'deliverOrder'])->name('search.deliver-order');
        Route::post('/search/orders/{order}/nudge', [AttendanceSearchController::class, 'nudgeOrder'])->name('search.nudge-order');
        Route::get('/correct', [AttendanceCorrectionController::class, 'index'])->name('correct')->middleware('role:owner,general_manager,section_manager');
        Route::post('/correct', [AttendanceCorrectionController::class, 'store'])->name('correct.store')->middleware('role:owner,general_manager,section_manager');
        Route::get('/create', [AttendanceController::class, 'create'])->name('create');
        Route::get('/customers/lookup', [VenueCustomerLookupController::class, 'show'])->name('customers.lookup');
        Route::post('/neighborhoods', [AttendantNeighborhoodController::class, 'store'])->name('neighborhoods.store');
        Route::post('/locations', [AttendantServiceLocationController::class, 'store'])->name('locations.store');
        Route::post('/take-order', [AttendanceController::class, 'takeOrder'])->name('take-order');
        Route::post('/', [AttendanceController::class, 'store'])->name('store');
        Route::get('/{attendance}', [AttendanceController::class, 'show'])->name('show');
        Route::put('/{attendance}', [AttendanceController::class, 'update'])->name('update');
        Route::put('/{attendance}/link-tab', [AttendanceController::class, 'linkTab'])->name('link-tab');
        Route::get('/{attendance}/orders', [AttendanceController::class, 'orders'])->name('orders');
        Route::post('/{attendance}/orders', [OrderController::class, 'store'])->name('orders.store');
    });

    // Order Taker
    Route::get('/orders/take/{attendance}', [OrderController::class, 'create'])->name('orders.take')->middleware('module:menu');
    Route::put('/orders/items/{item}/ready', [OrderItemController::class, 'markReady'])->name('orders.items.ready')->middleware('module:menu');
    Route::delete('/orders/items/{item}', [OrderItemController::class, 'destroy'])->name('orders.items.destroy')->middleware(['module:menu', 'role:owner,general_manager,section_manager']);

    // Service requests — shared by the Direct Garçom panel and the Attendances panel,
    // deliberately outside module:direct_waiter/module:taker (ServiceRequest is already
    // scoped to the current venue via TenantScope).
    Route::prefix('service-requests')->name('service-requests.')->group(function () {
        Route::put('/{serviceRequest}/acknowledge', [ServiceRequestController::class, 'acknowledge'])->name('acknowledge');
        Route::put('/{serviceRequest}/resolve', [ServiceRequestController::class, 'resolve'])->name('resolve');
        Route::put('/{serviceRequest}/assign', [ServiceRequestController::class, 'assign'])->name('assign');
        Route::put('/{serviceRequest}/release', [ServiceRequestController::class, 'release'])->name('release');
    });

    // Kitchen KDS
    Route::prefix('kitchen')->name('kitchen.')->middleware('module:kds')->group(function () {
        Route::get('/kds', [KdsController::class, 'index'])->name('kds');
        Route::put('/items/{item}/status', [KdsController::class, 'updateItemStatus'])->name('items.status');
        Route::put('/orders/{order}/advance-delivery-status', [KdsController::class, 'advanceDeliveryStatus'])->name('orders.advance-delivery-status');
    });

    // Module scaffolds
    Route::prefix('delivery')->name('delivery.')->middleware('module:delivery')->group(function () {
        Route::get('/', [DeliveryDashboardController::class, 'index'])->name('index');
        Route::put('/settings', [DeliveryDashboardController::class, 'updateSettings'])->name('settings.update');
        Route::get('/qr/png', [DeliveryDashboardController::class, 'qrPng'])->name('qr-png');
        Route::get('/qr/svg', [DeliveryDashboardController::class, 'qrSvg'])->name('qr-svg');
        Route::get('/qr/pdf', [DeliveryDashboardController::class, 'qrPdf'])->name('qr-pdf');
        Route::post('/fee-zones', [DeliveryFeeZoneController::class, 'store'])->name('fee-zones.store');
        Route::put('/fee-zones/{feeZone}', [DeliveryFeeZoneController::class, 'update'])->name('fee-zones.update');
        Route::delete('/fee-zones/{feeZone}', [DeliveryFeeZoneController::class, 'destroy'])->name('fee-zones.destroy');
    });
    Route::prefix('fiscal-note')->name('fiscal-note.')->middleware(['module:fiscal_note', 'role:owner,general_manager'])->group(function () {
        Route::get('/', [FiscalNoteDashboardController::class, 'index'])->name('index');
        Route::post('/comandas/{attendance}/emitir', [NotasController::class, 'emitir'])->name('emitir');
        Route::post('/notas/{fiscalNote}/reenviar', [NotasController::class, 'reenviar'])->name('reenviar');
        Route::post('/notas/{fiscalNote}/reemitir', [NotasController::class, 'reemitir'])->name('reemitir');
        Route::patch('/notas/{fiscalNote}/documento-consumidor', [NotasController::class, 'atualizarDocumento'])->middleware('throttle:10,1')->name('documento-consumidor');
        Route::post('/notas/{fiscalNote}/sincronizar', [NotasController::class, 'sincronizar'])->middleware('throttle:10,1')->name('notas.sincronizar');
        Route::post('/notas/{fiscalNote}/cancelamento', [NotasController::class, 'cancelar'])->middleware('throttle:5,1')->name('notas.cancelamento');
        Route::get('/notas/{fiscalNote}/xml', [NotaDocumentoController::class, 'xml'])->middleware('throttle:30,1')->name('notas.xml');
        Route::get('/notas/{fiscalNote}/pdf', [NotaDocumentoController::class, 'pdf'])->middleware('throttle:30,1')->name('notas.pdf');
    });
    Route::get('/voice-command', [VoiceCommandDashboardController::class, 'index'])->name('voice-command.index')->middleware('module:voice_command');
    Route::get('/production', [ProductionDashboardController::class, 'index'])->name('production.index')->middleware(['module:production_dashboard', 'role:owner,general_manager,section_manager']);
    Route::get('/finance', [FinanceDashboardController::class, 'index'])->name('finance.index')->middleware(['module:financial_dashboard', 'role:owner,general_manager']);
    Route::get('/direct-waiter', [DirectWaiterDashboardController::class, 'index'])->name('direct-waiter.index')->middleware('module:direct_waiter');
    Route::get('/direct-print', [DirectPrintDashboardController::class, 'index'])->name('direct-print.index')->middleware('module:direct_print');

    // Payment
    Route::prefix('payment')->name('payment.')->middleware('module:menu')->group(function () {
        Route::get('/{attendance}', [PaymentController::class, 'show'])->name('show');
        Route::post('/{attendance}', [PaymentController::class, 'store'])->name('store');
    });

    // Support — available to all authenticated users with a venue context
    Route::prefix('support')->name('support.')->middleware('module:menu')->group(function () {
        Route::get('/', [SupportDashboardController::class, 'index'])->name('dashboard');

        Route::prefix('tickets')->name('tickets.')->group(function () {
            Route::get('/', [TicketController::class, 'index'])->name('index');
            Route::get('/create', [TicketController::class, 'create'])->name('create');
            Route::post('/', [TicketController::class, 'store'])->name('store');
            Route::get('/{ticketId}', [TicketController::class, 'show'])->name('show');
            Route::post('/{ticketId}/messages', [TicketMessageController::class, 'store'])->name('messages.store');
            Route::post('/{ticketId}/close', [TicketController::class, 'close'])->name('close');
            Route::post('/{ticketId}/rate', [TicketRatingController::class, 'store'])->name('rate');
        });

        Route::prefix('tutorials')->name('tutorials.')->group(function () {
            Route::get('/', [TutorialController::class, 'index'])->name('index');
            Route::get('/{slug}', [TutorialController::class, 'show'])->name('show');
        });

        Route::get('/attachments/{attachmentId}', [TutorialController::class, 'attachment'])->name('attachments.show');
    });

    // Subscription self-management — owner or general manager only.
    // Deliberately outside `module:menu`: a tenant whose menu module lapsed
    // must still be able to reach billing to pay and restore access.
    Route::prefix('settings/subscription')->name('settings.subscription.')->middleware(['role:owner,general_manager'])->group(function () {
        Route::get('/', [SubscriptionController::class, 'index'])->name('index');
        Route::get('/usage', SubscriptionUsageController::class)->name('usage');
        Route::post('/plan-change-requests', [VenuePlanChangeRequestController::class, 'store'])->name('plan-change-requests.store');
        Route::delete('/plan-change-requests/{changeRequest}', [VenuePlanChangeRequestController::class, 'destroy'])->name('plan-change-requests.destroy');
        Route::post('/cancel', [SubscriptionController::class, 'cancel'])->name('cancel');
        Route::post('/gateway/activate', [SubscriptionController::class, 'activateGateway'])->name('gateway.activate');
        Route::post('/venues/{venue}/modules', [SubscriptionController::class, 'store'])->name('modules.store');
        Route::delete('/venues/{venue}/modules/{moduleCode}', [SubscriptionController::class, 'destroy'])->name('modules.destroy');

        Route::get('/invoices', [SubscriptionInvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/{invoiceType}/{invoiceId}', [SubscriptionInvoiceController::class, 'show'])->name('invoices.show');
        Route::post('/invoices/{invoiceType}/{invoiceId}/pay', [SubscriptionInvoiceController::class, 'pay'])->name('invoices.pay');

        Route::get('/payment-methods', [SubscriptionPaymentMethodController::class, 'index'])->name('payment-methods.index');
        Route::post('/payment-methods', [SubscriptionPaymentMethodController::class, 'store'])->name('payment-methods.store');
        Route::post('/payment-methods/{method}/default', [SubscriptionPaymentMethodController::class, 'setDefault'])->name('payment-methods.default');
        Route::delete('/payment-methods/{method}', [SubscriptionPaymentMethodController::class, 'destroy'])->name('payment-methods.destroy');

        Route::get('/billing-address', [SubscriptionBillingAddressController::class, 'edit'])->name('billing-address.edit');
        Route::put('/billing-address/{type}', [SubscriptionBillingAddressController::class, 'update'])->name('billing-address.update');
    });

    // Settings — owner or general manager only
    Route::prefix('settings')->name('settings.')->middleware(['module:menu', 'role:owner,general_manager'])->group(function () {
        Route::get('/', fn () => Inertia::render('Settings/Index'))->name('index');

        Route::get('/venue', [VenueController::class, 'edit'])->name('venue');
        Route::put('/venue', [VenueController::class, 'update'])->name('venue.update');

        Route::get('/general', [VenueSettingsController::class, 'edit'])->name('general');
        Route::put('/general', [VenueSettingsController::class, 'update'])->name('general.update');

        Route::get('/kitchen-stations', [KitchenStationController::class, 'index'])->name('kitchen-stations.index');
        Route::post('/kitchen-stations', [KitchenStationController::class, 'store'])->name('kitchen-stations.store');
        Route::put('/kitchen-stations/{station}', [KitchenStationController::class, 'update'])->name('kitchen-stations.update');
        Route::delete('/kitchen-stations/{station}', [KitchenStationController::class, 'destroy'])->name('kitchen-stations.destroy');

        Route::get('/waiter-call-phrases', [WaiterCallPhraseController::class, 'index'])->name('waiter-call-phrases.index');
        Route::put('/waiter-call-phrases', [WaiterCallPhraseController::class, 'update'])->name('waiter-call-phrases.update');

        Route::get('/preparation-statuses', [PreparationStatusController::class, 'index'])->name('preparation-statuses.index');
        Route::post('/preparation-statuses', [PreparationStatusController::class, 'store'])->name('preparation-statuses.store');
        Route::put('/preparation-statuses/{status}', [PreparationStatusController::class, 'update'])->name('preparation-statuses.update');
        Route::delete('/preparation-statuses/{status}', [PreparationStatusController::class, 'destroy'])->name('preparation-statuses.destroy');

        Route::post('/service-locations/range', [ServiceLocationController::class, 'storeRange'])->name('service-locations.range');
        Route::put('/service-locations/{location}', [ServiceLocationController::class, 'update'])->name('service-locations.update');
        Route::delete('/service-locations/{location}', [ServiceLocationController::class, 'destroy'])->name('service-locations.destroy');
        Route::post('/service-locations/{location}/qr', [ServiceLocationController::class, 'generateQr'])->name('service-locations.qr');
        Route::get('/service-locations/{location}/qr-pdf', [ServiceLocationController::class, 'qrPdf'])->name('service-locations.qr-pdf');
        Route::get('/service-locations/{location}/qr-png', [ServiceLocationController::class, 'qrPng'])->name('service-locations.qr-png');
        Route::get('/service-locations/{location}/qr-svg', [ServiceLocationController::class, 'qrSvg'])->name('service-locations.qr-svg');

        Route::get('/attendance-channels', [AttendanceChannelController::class, 'index'])->name('attendance-channels.index');
        Route::post('/attendance-channels/reorder', [AttendanceChannelController::class, 'reorder'])->name('attendance-channels.reorder');
        Route::post('/attendance-channels', [AttendanceChannelController::class, 'store'])->name('attendance-channels.store');
        Route::put('/attendance-channels/{channel}', [AttendanceChannelController::class, 'update'])->name('attendance-channels.update');
        Route::delete('/attendance-channels/{channel}', [AttendanceChannelController::class, 'destroy'])->name('attendance-channels.destroy');
        Route::delete('/attendance-channels/{channel}/locations', [AttendanceChannelController::class, 'destroyLocations'])->name('attendance-channels.locations.destroy');
        Route::get('/tabs', [TabController::class, 'index'])->name('tabs.index');
        Route::put('/tabs/enabled', [TabController::class, 'updateEnabled'])->name('tabs.enabled');
        Route::post('/tabs', [TabController::class, 'store'])->name('tabs.store');
        Route::post('/tabs/range', [TabController::class, 'storeRange'])->name('tabs.range');
        Route::put('/tab-series/{series}', [TabController::class, 'updateSeries'])->name('tab-series.update');
        Route::delete('/tab-series/{series}', [TabController::class, 'destroySeries'])->name('tab-series.destroy');
        Route::delete('/tabs/{tab}', [TabController::class, 'destroy'])->name('tabs.destroy');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');

        Route::prefix('fiscal')->name('fiscal.')->middleware(['module:fiscal_note', 'role:owner,general_manager'])->group(function () {
            Route::get('/', [VenueFiscalController::class, 'edit'])->name('edit');
            Route::put('/', [VenueFiscalController::class, 'update'])->name('update');
            Route::post('/emitente', [VenueFiscalController::class, 'emitente'])->name('emitente');
            Route::post('/certificado', [VenueFiscalController::class, 'certificado'])->name('certificado');
            Route::post('/certificado/testar', [VenueFiscalController::class, 'testarCertificado'])->middleware('throttle:5,1')->name('certificado.testar');
            Route::put('/ambiente', [VenueFiscalController::class, 'ambiente'])->middleware('throttle:5,1')->name('ambiente');
            Route::put('/csc', [VenueFiscalController::class, 'csc'])->name('csc');
            Route::put('/gatilhos', [VenueFiscalController::class, 'gatilhos'])->name('gatilhos');
            Route::get('/situacao', [VenueFiscalController::class, 'situacao'])->name('situacao');

            Route::prefix('catalogo')->name('catalogo.')->group(function () {
                Route::get('/', [VenueFiscalCatalogController::class, 'index'])->name('index');
                Route::put('/padroes', [VenueFiscalCatalogController::class, 'padroes'])->name('padroes');
                Route::put('/produtos/{product}', [VenueFiscalCatalogController::class, 'atualizarProduto'])->name('produtos.update');
                Route::put('/combos/{combo}', [VenueFiscalCatalogController::class, 'atualizarCombo'])->name('combos.update');
                Route::put('/lote', [VenueFiscalCatalogController::class, 'lote'])->name('lote');
            });
        });
    });
});
