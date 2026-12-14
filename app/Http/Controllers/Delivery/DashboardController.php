<?php

namespace App\Http\Controllers\Delivery;

use App\Actions\Delivery\UpdateDeliverySettingsAction;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Delivery\UpdateDeliverySettingsRequest;
use App\Http\Resources\DeliveryFeeZoneResource;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use App\Services\GuestTokenService;
use Barryvdh\DomPDF\Facade\Pdf;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\SvgWriter;
use Endroid\QrCode\Writer\WriterInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(private readonly GuestTokenService $tokenService) {}

    public function index(): Response
    {
        $venue = app('tenant');

        $settings = VenueSettings::where('venue_id', $venue->id)->first();

        return Inertia::render('Delivery/Index', [
            'deliveryLink' => $this->deliveryUrl($venue),
            'feeZones' => DeliveryFeeZoneResource::collection($venue->deliveryFeeZones()->orderBy('sort_order')->get()),
            'availablePaymentMethods' => PaymentMethod::values(),
            'settings' => [
                'accepted_delivery_payment_methods' => $settings?->acceptedDeliveryPaymentMethods() ?? [],
                'delivery_enabled' => $settings?->delivery_enabled ?? true,
                'pickup_enabled' => $settings?->pickup_enabled ?? true,
            ],
        ]);
    }

    public function updateSettings(UpdateDeliverySettingsRequest $request, UpdateDeliverySettingsAction $action): RedirectResponse
    {
        $venue = app('tenant');

        $action->execute($venue, $request->validated());

        return back()->with('success', 'Delivery settings updated.');
    }

    public function qrPng(Request $request): HttpResponse
    {
        $venue = app('tenant');
        $filename = 'qr-delivery-'.str($venue->name)->slug().'.png';
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($this->qrBinary($venue, new PngWriter), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
        ]);
    }

    public function qrSvg(Request $request): HttpResponse
    {
        $venue = app('tenant');
        $filename = 'qr-delivery-'.str($venue->name)->slug().'.svg';
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($this->qrBinary($venue, new SvgWriter), 200, [
            'Content-Type' => 'image/svg+xml',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
        ]);
    }

    public function qrPdf(Request $request): HttpResponse
    {
        $venue = app('tenant');
        $deliveryUrl = $this->deliveryUrl($venue);
        $qrBase64 = 'data:image/png;base64,'.base64_encode($this->qrBinary($venue, new PngWriter));

        $logoBase64 = null;
        $logoContents = $venue->logoFileContents();
        if ($logoContents !== null) {
            $rawLogo = (string) $venue->getRawOriginal('logo_url');
            $mime = 'image/png';
            if (str_ends_with(strtolower($rawLogo), '.jpg') || str_ends_with(strtolower($rawLogo), '.jpeg')) {
                $mime = 'image/jpeg';
            } elseif (str_ends_with(strtolower($rawLogo), '.webp')) {
                $mime = 'image/webp';
            }
            $logoBase64 = 'data:'.$mime.';base64,'.base64_encode($logoContents);
        }

        $pdf = Pdf::loadView('pdf.delivery-qr', [
            'venueName' => $venue->name,
            'qrBase64' => $qrBase64,
            'logoBase64' => $logoBase64,
            'deliveryUrl' => $deliveryUrl,
        ])->setPaper('a4', 'portrait');

        $filename = 'qr-delivery-'.str($venue->name)->slug().'.pdf';

        return $request->boolean('download')
            ? $pdf->download($filename)
            : $pdf->stream($filename);
    }

    private function deliveryUrl(Venue $venue): string
    {
        return url('/delivery/'.$this->tokenService->encodeVenueOnly($venue));
    }

    private function qrBinary(Venue $venue, WriterInterface $writer): string
    {
        return (new Builder(
            writer: $writer,
            data: $this->deliveryUrl($venue),
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: 400,
            margin: 10,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
        ))->build()->getString();
    }
}
