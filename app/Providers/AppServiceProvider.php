<?php

namespace App\Providers;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Contracts\Sms\SmsProviderContract;
use App\Contracts\Subscription\PaymentGatewayContract;
use App\Enums\ProfileEnum;
use App\Enums\UserRole;
use App\Events\Kitchen\ItemStatusUpdated;
use App\Events\Orders\OrderPlaced;
use App\Events\Orders\ServiceRequestCreated;
use App\Listeners\Billing\RecordKdsUsage;
use App\Listeners\Billing\RecordOrderModuleUsage;
use App\Listeners\Billing\RecordServiceRequestUsage;
use App\Listeners\Kitchen\BroadcastNewOrderByStation;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsClient;
use App\Services\Sms\FakeSmsProvider;
use App\Services\Sms\TwilioSmsProvider;
use App\Services\Subscription\AsaasPaymentGateway;
use App\Services\Subscription\FakePaymentGateway;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Twilio\Rest\Client as TwilioClient;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PaymentGatewayContract::class, $this->resolvePaymentGateway());

        // Lazy: only resolves (and only throws if Twilio credentials are missing) once
        // something actually requests SmsProviderContract, instead of on every boot.
        $this->app->bind(SmsProviderContract::class, fn () => $this->app->make($this->resolveSmsProvider()));

        // Lazy e não-singleton: não derruba o boot de quem não usa NotaFlows e não
        // retém credencial delegada entre requests/testes (P4).
        $this->app->bind(NotaFlowsContract::class, fn () => $this->app->make($this->resolveNotaFlowsDriver()));

        $this->app->singleton(TwilioClient::class, fn () => new TwilioClient(
            config('services.twilio.sid'),
            config('services.twilio.token'),
        ));
    }

    /**
     * Resolve the configured payment gateway implementation.
     *
     * Falling back to the fake gateway outside local/testing would let a
     * production deploy "charge" customers without ever moving money, so the
     * boot is aborted instead.
     *
     * @return class-string<PaymentGatewayContract>
     */
    private function resolvePaymentGateway(): string
    {
        $gateway = config('subscription.payment.gateway');
        $isLocal = $this->app->environment(['local', 'testing']);

        if (! $gateway) {
            if (! $isLocal) {
                throw new RuntimeException('SUBSCRIPTION_PAYMENT_GATEWAY must be configured in non-local environments.');
            }

            return FakePaymentGateway::class;
        }

        if (! is_subclass_of($gateway, PaymentGatewayContract::class)) {
            throw new RuntimeException("SUBSCRIPTION_PAYMENT_GATEWAY [{$gateway}] must implement ".PaymentGatewayContract::class.'.');
        }

        if (! $isLocal && $gateway === FakePaymentGateway::class) {
            throw new RuntimeException('FakePaymentGateway cannot be used outside local/testing environments.');
        }

        if (! $isLocal && $gateway === AsaasPaymentGateway::class && ! config('services.asaas.access_token')) {
            throw new RuntimeException('ASAAS_ACCESS_TOKEN must be configured to use the Asaas gateway.');
        }

        return $gateway;
    }

    /**
     * Resolve the configured SMS/OTP provider implementation.
     *
     * Falling back to the fake provider outside local/testing would let a
     * production deploy "send" SMS/OTP codes without ever reaching the
     * customer's phone, so the boot is aborted instead.
     *
     * @return class-string<SmsProviderContract>
     */
    private function resolveSmsProvider(): string
    {
        $isLocal = $this->app->environment(['local', 'testing']);

        if (! $isLocal) {
            if (! config('services.twilio.sid') || ! config('services.twilio.token')) {
                throw new RuntimeException('TWILIO_ACCOUNT_SID and TWILIO_AUTH_TOKEN must be configured in non-local environments.');
            }

            return TwilioSmsProvider::class;
        }

        return config('sms.provider') ?: FakeSmsProvider::class;
    }

    /**
     * Resolve the configured NotaFlows driver implementation.
     *
     * Null -> fake em local/testing, real nos demais ambientes. Fora de
     * local/testing o fake é recusado e o real exige base_url/client_id/
     * client_secret; a mensagem cita apenas os nomes das variáveis.
     *
     * @return class-string<NotaFlowsContract>
     */
    private function resolveNotaFlowsDriver(): string
    {
        $isLocal = $this->app->environment(['local', 'testing']);
        $driver = config('notaflows.driver');

        if ($driver === null || $driver === '') {
            if ($isLocal) {
                return FakeNotaFlowsClient::class;
            }

            $driver = 'real';
        }

        return match ($driver) {
            'fake' => $isLocal
                ? FakeNotaFlowsClient::class
                : throw new RuntimeException('NOTA_FLOWS_DRIVER=fake não é permitido fora de local/testing.'),
            'real' => $this->resolveNotaFlowsRealDriver($isLocal),
            default => throw new RuntimeException(sprintf(
                'NOTA_FLOWS_DRIVER inválido [%s]: use real, fake ou vazio.',
                is_scalar($driver) ? (string) $driver : 'valor inválido',
            )),
        };
    }

    /**
     * @return class-string<NotaFlowsContract>
     */
    private function resolveNotaFlowsRealDriver(bool $isLocal): string
    {
        if (! $isLocal) {
            $faltando = [];

            if (blank(config('notaflows.base_url'))) {
                $faltando[] = 'NOTA_FLOWS_BASE_URL';
            }

            if (blank(config('notaflows.client_id'))) {
                $faltando[] = 'NOTA_FLOWS_CLIENT_ID_REVENDEDOR';
            }

            if (blank(config('notaflows.client_secret'))) {
                $faltando[] = 'NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR';
            }

            if ($faltando !== []) {
                throw new RuntimeException(
                    'NOTA_FLOWS_DRIVER=real exige '.implode(', ', $faltando).' configurados fora de local/testing.'
                );
            }
        }

        return NotaFlowsClient::class;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Inertia props are plain arrays/objects everywhere in this app (no existing
        // Resource used the "data" envelope); keep new Resources consistent with that.
        JsonResource::withoutWrapping();

        Event::listen(OrderPlaced::class, BroadcastNewOrderByStation::class);
        Event::listen(OrderPlaced::class, RecordOrderModuleUsage::class);
        Event::listen(ItemStatusUpdated::class, RecordKdsUsage::class);
        Event::listen(ServiceRequestCreated::class, RecordServiceRequestUsage::class);
        Event::listen(Registered::class, SendEmailVerificationNotification::class);

        // The operational role lives in the `user_venue` pivot, never on the user
        // row: gates defined over `$user->role` read a non-existent attribute and
        // always denied.
        Gate::define('manage-menu', fn (User $user) => in_array($user->currentVenueRole(), [
            UserRole::Owner,
            UserRole::GeneralManager,
        ], true));

        Gate::define('manage-settings', fn (User $user) => in_array($user->currentVenueRole(), [
            UserRole::Owner,
            UserRole::GeneralManager,
        ], true));

        Gate::define('manage-users', fn (User $user) => in_array($user->currentVenueRole(), [
            UserRole::Owner,
            UserRole::GeneralManager,
        ], true));

        Gate::define('access-corporation', fn (User $user) => in_array($user->currentVenueRole(), [
            UserRole::Owner,
            UserRole::GeneralManager,
        ], true));

        Gate::define('register-payment', fn (User $user) => in_array($user->currentVenueRole(), [
            UserRole::Owner,
            UserRole::GeneralManager,
            UserRole::SectionManager,
            UserRole::Attendant,
        ], true));

        Gate::define('view-invoice', fn (User $user) => in_array($user->profile, [
            ProfileEnum::SuperAdmin,
            ProfileEnum::Finance,
            ProfileEnum::ReadOnly,
        ], true));

        Gate::define('manage-subscription', fn (User $user) => in_array($user->currentVenueRole(), [
            UserRole::Owner,
            UserRole::GeneralManager,
        ], true));

        RateLimiter::for('delivery-customer-lookup', fn (Request $request) => [
            Limit::perMinute(5)->by('phone:'.$this->normalizePhoneForRateLimit((string) $request->query('phone'))),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('delivery-phone-otp', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by('phone:'.$this->normalizePhoneForRateLimit((string) $request->input('phone'))),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('notaflows-webhook', function (Request $request) {
            $origem = $request->route('vinculo') ?? $request->route('transferencia') ?? 'desconhecido';
            $limite = (int) config('notaflows.webhook.limite_por_minuto', 600);

            return Limit::perMinute(max(1, $limite))
                ->by('notaflows-webhook:'.$origem.'|'.$request->ip());
        });
    }

    /**
     * Strip formatting so "(11) 99999-8888" and "11999998888" share the same rate-limit bucket.
     */
    private function normalizePhoneForRateLimit(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }
}
