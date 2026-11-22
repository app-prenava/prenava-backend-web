<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Status Pembayaran - Prenava</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: #F8F9FA;
            margin: 0;
            padding: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 80vh;
        }
        .card {
            background: #FFFFFF;
            max-width: 420px;
            width: 100%;
            border-radius: 16px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.06);
            padding: 32px 24px;
            text-align: center;
        }
        .icon {
            width: 64px;
            height: 64px;
            border-radius: 50%;
            margin: 0 auto 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 32px;
        }
        .success { background: #E8F5E9; color: #2E7D32; }
        .pending { background: #FFF3E0; color: #E65100; }
        h1 { font-size: 20px; color: #1E293B; margin: 0 0 8px; }
        p { font-size: 14px; color: #64748B; margin: 0 0 20px; line-height: 1.5; }
        .order-info {
            background: #F1F5F9;
            border-radius: 8px;
            padding: 12px;
            font-size: 13px;
            color: #334155;
            margin-bottom: 24px;
            word-break: break-all;
        }
        .btn {
            display: inline-block;
            background: #E91E63;
            color: #FFFFFF;
            text-decoration: none;
            padding: 12px 24px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 14px;
        }
    </style>
</head>
<body>
    <div class="card">
        @if($isSuccess)
            <div class="icon success">&#10003;</div>
            <h1>Pembayaran Berhasil!</h1>
            <p>Terima kasih. Pembayaran Anda telah kami terima. Dana kini tersimpan aman di rekening bersama Prenava.</p>
        @else
            <div class="icon pending">&#9203;</div>
            <h1>Menunggu Pembayaran</h1>
            <p>Kami sedang memproses status pembayaran Anda. Silakan buka aplikasi Prenava untuk memeriksa riwayat pesanan.</p>
        @endif

        <div class="order-info">
            <strong>Nomor Pesanan:</strong><br>
            {{ $merchantOrderId ?? '-' }}
        </div>

        <a href="https://prenava.id" class="btn">Kembali ke Aplikasi</a>
    </div>
</body>
</html>
