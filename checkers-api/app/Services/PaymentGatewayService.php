<?php

namespace App\Services;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

class PaymentGatewayService
{
    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.payment_gateway.url'), '/');
    }

    public function chargePayment(string $type, string $reference, int $value): array
    {
        $response = Http::acceptJson()
            ->timeout(10)
            ->post("{$this->baseUrl}/api/payments", [
                'type' => strtoupper($type),
                'reference' => $reference,
                'value' => $value,
            ]);

        $response->throw();

        return $response->json() ?? ['status' => 'paid'];
    }

    public function processWithdraw(string $type, string $reference, int $value): array
    {
        $response = Http::acceptJson()
            ->timeout(10)
            ->post("{$this->baseUrl}/api/withdraws", [
                'type' => strtoupper($type),
                'reference' => $reference,
                'value' => $value,
            ]);

        $response->throw();

        return $response->json() ?? ['status' => 'transferred'];
    }
}