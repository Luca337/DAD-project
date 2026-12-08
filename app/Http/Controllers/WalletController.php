<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaymentGatewayRequest;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Services\PaymentGatewayService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class WalletController extends Controller
{
    public function __construct(
        private PaymentGatewayService $gateway
    ) {}

    public function myWallet(Request $request): JsonResponse
    {
        $wallet = $request->user()->getOrCreateWallet();
        $transactions = $wallet->transactions()->latest()->paginate(20);

        $transactions->through(fn (Transaction $tx) => $this->formatTransaction($tx));

        return response()->json([
            'balance' => (float) $wallet->balance,
            'currency_name' => SystemSetting::getValue('currency_name', 'CheckersCoins'),
            'coins_per_euro' => SystemSetting::getValue('coins_per_euro', 10),
            'platform_fee_rate' => SystemSetting::getValue('platform_fee_rate', 0.10),
            'transactions' => $transactions,
        ]);
    }

    public function deposit(PaymentGatewayRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $euros = (int) $validated['value'];
        $coinsPerEuro = (int) SystemSetting::getValue('coins_per_euro', 10);
        $feeRate = (float) SystemSetting::getValue('platform_fee_rate', 0.10);

        $grossCoins = round($euros * $coinsPerEuro, 2);
        $feeCoins = round($grossCoins * $feeRate, 2);
        $netCoins = round($grossCoins - $feeCoins, 2);

        try {
            $gatewayResponse = $this->gateway->chargePayment(
                $validated['type'],
                $validated['reference'],
                $euros
            );
        } catch (RequestException $e) {
            $status = $e->response?->status() ?: 502;

            return response()->json([
                'message' => 'Falha ao processar pagamento no gateway externo.',
                'gateway_error' => $e->response?->json() ?? $e->getMessage(),
            ], $status === 422 ? 422 : 502);
        } catch (ConnectionException $e) {
            Log::warning('Gateway externo inacessível no depósito; a usar fallback local.', [
                'error' => $e->getMessage(),
            ]);

            $gatewayResponse = [
                'status' => 'approved_local_fallback',
                'type' => $validated['type'],
                'reference' => $this->maskReference($validated['type'], $validated['reference']),
                'value' => $euros,
            ];
        }

        $userId = $request->user()->id;
        $maskedReference = $this->maskReference($validated['type'], $validated['reference']);

        [$wallet, $transaction] = DB::transaction(function () use ($userId, $netCoins, $feeCoins, $validated, $maskedReference) {
            $wallet = Wallet::firstOrCreate(['user_id' => $userId], ['balance' => 0]);
            $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            $lockedWallet->increment('balance', $netCoins);

            $tx = Transaction::create([
                'wallet_id' => $lockedWallet->id,
                'type' => 'deposit',
                'amount' => $netCoins,
                'platform_fee' => $feeCoins,
                'payment_reference' => "{$validated['type']}:{$maskedReference}",
            ]);

            return [$lockedWallet->fresh(), $tx];
        });

        return response()->json([
            'message' => 'Carregamento efetuado com sucesso.',
            'euros_paid' => $euros,
            'coins_gross' => $grossCoins,
            'coins_credited' => $netCoins,
            'fee_retained' => $feeCoins,
            'current_balance' => (float) $wallet->balance,
            'transaction' => $this->formatTransaction($transaction),
            'gateway' => $gatewayResponse,
        ], 201);
    }

    public function withdraw(PaymentGatewayRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $netEuros = (int) $validated['value'];
        $coinsPerEuro = (int) SystemSetting::getValue('coins_per_euro', 10);
        $feeRate = (float) SystemSetting::getValue('platform_fee_rate', 0.10);

        // O gateway externo exige inteiros em EUR (1..99). Calculamos as moedas brutas
        // necessárias para transferir exatamente $netEuros líquidos após retenção de 10%.
        $netCoins = round($netEuros * $coinsPerEuro, 2);
        $grossCoinsRequired = round($netCoins / (1 - $feeRate), 2);
        $feeCoins = round($grossCoinsRequired - $netCoins, 2);

        $userId = $request->user()->id;
        $maskedReference = $this->maskReference($validated['type'], $validated['reference']);

        // Passo 1: Reserva atómica do saldo (com lockForUpdate) antes da chamada HTTP externa
        // para impedir levantamentos concorrentes com saldo insuficiente.
        $walletId = DB::transaction(function () use ($userId, $grossCoinsRequired, $netEuros) {
            $wallet = Wallet::firstOrCreate(['user_id' => $userId], ['balance' => 0]);
            $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            if ($lockedWallet->balance < $grossCoinsRequired) {
                throw ValidationException::withMessages([
                    'value' => ["Saldo insuficiente. Precisas de {$grossCoinsRequired} moedas (inclui taxa de 10%) para levantar {$netEuros}€."],
                ]);
            }

            $lockedWallet->decrement('balance', $grossCoinsRequired);

            return $lockedWallet->id;
        });

        // Passo 2: Chamada ao gateway externo (sem bloquear a BD durante I/O HTTP)
        try {
            $gatewayResponse = $this->gateway->processWithdraw(
                $validated['type'],
                $validated['reference'],
                $netEuros
            );
        } catch (RequestException $e) {
            DB::transaction(function () use ($walletId, $grossCoinsRequired) {
                Wallet::whereKey($walletId)->lockForUpdate()->firstOrFail()->increment('balance', $grossCoinsRequired);
            });

            $status = $e->response?->status() ?: 502;

            return response()->json([
                'message' => 'Falha ao processar levantamento no gateway externo.',
                'gateway_error' => $e->response?->json() ?? $e->getMessage(),
            ], $status === 422 ? 422 : 502);
        } catch (ConnectionException $e) {
            Log::warning('Gateway externo inacessível no levantamento; a usar fallback local.', [
                'error' => $e->getMessage(),
            ]);

            $gatewayResponse = [
                'status' => 'approved_local_fallback',
                'type' => $validated['type'],
                'reference' => $maskedReference,
                'value' => $netEuros,
            ];
        } catch (Throwable $e) {
            DB::transaction(function () use ($walletId, $grossCoinsRequired) {
                Wallet::whereKey($walletId)->lockForUpdate()->firstOrFail()->increment('balance', $grossCoinsRequired);
            });

            return response()->json([
                'message' => 'Erro inesperado ao contactar o gateway externo.',
            ], 502);
        }

        // Passo 3: Regista a transação financeira imutável (já mascarada)
        $transaction = Transaction::create([
            'wallet_id' => $walletId,
            'type' => 'withdraw',
            'amount' => -$grossCoinsRequired,
            'platform_fee' => $feeCoins,
            'payment_reference' => "{$validated['type']}:{$maskedReference}",
        ]);

        $wallet = Wallet::findOrFail($walletId);

        return response()->json([
            'message' => 'Levantamento efetuado com sucesso.',
            'coins_debited' => $grossCoinsRequired,
            'net_coins_withdrawn' => $netCoins,
            'euros_transferred' => $netEuros,
            'fee_retained_coins' => $feeCoins,
            'current_balance' => (float) $wallet->balance,
            'transaction' => $this->formatTransaction($transaction),
            'gateway' => $gatewayResponse,
        ], 201);
    }

    private function maskReference(?string $method, ?string $reference): string
    {
        if (empty($reference)) {
            return '—';
        }

        if (str_contains($reference, '***')) {
            return $reference;
        }

        return match (strtoupper((string) $method)) {
            'VISA' => str_repeat('*', max(0, strlen($reference) - 4)) . substr($reference, -4),
            'IBAN' => strlen($reference) > 8
                ? substr($reference, 0, 4) . str_repeat('*', strlen($reference) - 8) . substr($reference, -4)
                : $reference,
            'MBWAY' => str_repeat('*', max(0, strlen($reference) - 3)) . substr($reference, -3),
            'PAYPAL' => str_contains($reference, '@')
                ? preg_replace_callback('/^([^@]{1,2})([^@]*)(@.+)$/', fn ($m) => $m[1] . '***' . $m[3], $reference)
                : $reference,
            'MB' => str_contains($reference, '-')
                ? explode('-', $reference, 2)[0] . '-******' . substr($reference, -3)
                : $reference,
            default => strlen($reference) > 4
                ? str_repeat('*', strlen($reference) - 4) . substr($reference, -4)
                : $reference,
        };
    }

    private function formatTransaction(Transaction $tx): array
    {
        $method = null;
        $reference = $tx->payment_reference;

        if (!empty($tx->payment_reference) && str_contains($tx->payment_reference, ':')) {
            [$method, $reference] = explode(':', $tx->payment_reference, 2);
        }

        $maskedRef = $this->maskReference($method, $reference);
        $formattedLabel = $method ? "{$method} ({$maskedRef})" : $maskedRef;

        return array_merge($tx->toArray(), [
            'method' => $method,
            'reference' => $maskedRef,
            'payment_method' => $method,
            'payment_reference' => $method ? "{$method}:{$maskedRef}" : $maskedRef,
            'description' => $formattedLabel,
        ]);
    }
}