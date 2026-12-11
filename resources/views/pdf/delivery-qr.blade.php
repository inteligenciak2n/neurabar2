<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8" />
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: DejaVu Sans, sans-serif;
            background: #ffffff;
            color: #1a2e3b;
        }

        .page {
            width: 100%;
            max-width: 420px;
            margin: 40px auto;
            padding: 32px;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            text-align: center;
        }

        .logo {
            width: 80px;
            height: 80px;
            object-fit: contain;
            border-radius: 8px;
            margin-bottom: 16px;
        }

        .badge {
            display: inline-block;
            background: #e2e8f0;
            color: #1a2e3b;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 4px 12px;
            border-radius: 999px;
            margin-bottom: 12px;
        }

        .venue-name {
            font-size: 22px;
            font-weight: 700;
            color: #1a2e3b;
            margin-bottom: 6px;
        }

        .subtitle {
            font-size: 14px;
            color: #64748b;
            margin-bottom: 24px;
        }

        .qr-wrapper {
            margin: 0 auto 20px;
            width: 220px;
            height: 220px;
        }

        .qr-wrapper img {
            width: 220px;
            height: 220px;
        }

        .instruction {
            font-size: 13px;
            color: #475569;
            line-height: 1.6;
            margin-bottom: 16px;
        }

        .url {
            font-size: 10px;
            color: #94a3b8;
            word-break: break-all;
        }

        .divider {
            border: none;
            border-top: 1px solid #e2e8f0;
            margin: 20px 0;
        }

        .powered {
            font-size: 10px;
            color: #cbd5e1;
        }
    </style>
</head>
<body>
    <div class="page">
        @if ($logoBase64)
            <img class="logo" src="{{ $logoBase64 }}" alt="{{ $venueName }}" />
        @endif

        <div>
            <span class="badge">Delivery</span>
        </div>

        <div class="venue-name">{{ $venueName }}</div>
        <div class="subtitle">Cardápio Digital de Delivery</div>

        <div class="qr-wrapper">
            <img src="{{ $qrBase64 }}" alt="QR Code Delivery" />
        </div>

        <p class="instruction">
            Escaneie o código acima com a câmera do seu celular para acessar o cardápio do estabelecimento e fazer seu pedido de delivery.
        </p>

        <p class="url">{{ $deliveryUrl }}</p>

        <hr class="divider" />

        <p class="powered" style="margin-top: 12px;">Powered by NeuraBar</p>
    </div>
</body>
</html>
