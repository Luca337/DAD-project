<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaymentGatewayRequest;
use App\Models\Transaction;
use App\Services\PaymentGatewayService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WalletController extends Controller
{
    private const FEE_RATE = 0.10; // Taxa fixa de 10%
    private const COINS_PER_EURO = 10; // 1€ = 10 moedas virtuais

    public function __construct(
        private PaymentGatewayService $gateway
    ) {}

    public function myWallet(Request $request): JsonResponse
    {
        $wallet = $request->user()->getOrCreateWallet();
        $wallet->load(['transactions' => fn ($q) => $q->latest()]);

        $formattedTransactions = $wallet->transactions->map(
            fn (Transaction $tx) => $this->formatTransaction($tx)
        );

        return response()->json([
            'balance' => (float) $wallet->balance,
            'transactions' => $formattedTransactions,
        ]);
    }

    public function deposit(PaymentGatewayRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $euros = (int) $validated['value'];
        $grossCoins = $euros * self::COINS_PER_EURO;
        $feeCoins = round($grossCoins * self::FEE_RATE, 2);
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
                'reference' => $validated['reference'],
                'value' => $euros,
            ];
        }

        $wallet = $request->user()->getOrCreateWallet();

        $transaction = DB::transaction(function () use ($wallet, $netCoins, $feeCoins, $validated) {
            $wallet->increment('balance', $netCoins);

            return Transaction::create([
                'wallet_id' => $wallet->id,
                'type' => 'deposit',
                'amount' => $netCoins,
                'platform_fee' => $feeCoins,
                'payment_reference' => "{$validated['type']}:{$validated['reference']}",
            ]);
        });

        return response()->json([
            'message' => 'Carregamento efetuado com sucesso.',
            'euros_paid' => $euros,
            'coins_credited' => $netCoins,
            'fee_retained' => $feeCoins,
            'current_balance' => (float) $wallet->fresh()->balance,
            'transaction' => $this->formatTransaction($transaction),
            'gateway' => $gatewayResponse,
        ], 201);
    }

    public function withdraw(PaymentGatewayRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $eurosRequested = (int) $validated['value'];
        $coinsRequired = $eurosRequested * self::COINS_PER_EURO;

        $wallet = $request->user()->getOrCreateWallet();

        if ($wallet->balance < $coinsRequired) {
            return response()->json([
                'message' => "Saldo insuficiente. Precisas de {$coinsRequired} moedas para levantar {$eurosRequested}€.",
            ], 422);
        }

        $feeEuros = round($eurosRequested * self::FEE_RATE, 2);
        $netEuros = max(1, (int) round($eurosRequested - $feeEuros));
        $feeCoins = round($coinsRequired * self::FEE_RATE, 2);

        try {
            $gatewayResponse = $this->gateway->processWithdraw(
                $validated['type'],
                $validated['reference'],
                $netEuros
            );
        } catch (RequestException $e) {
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
                'reference' => $validated['reference'],
                'value' => $netEuros,
            ];
        }

        $transaction = DB::transaction(function () use ($wallet, $coinsRequired, $feeCoins, $validated) {
            $wallet->decrement('balance', $coinsRequired);

            return Transaction::create([
                'wallet_id' => $wallet->id,
                'type' => 'withdraw',
                'amount' => -$coinsRequired,
                'platform_fee' => $feeCoins,
                'payment_reference' => "{$validated['type']}:{$validated['reference']}",
            ]);
        });

        return response()->json([
            'message' => 'Levantamento efetuado com sucesso.',
            'coins_debited' => $coinsRequired,
            'euros_transferred' => $netEuros,
            'fee_retained_coins' => $feeCoins,
            'current_balance' => (float) $wallet->fresh()->balance,
            'transaction' => $this->formatTransaction($transaction),
            'gateway' => $gatewayResponse,
        ], 201);
    }

    private function formatTransaction(Transaction $tx): array
    {
        $method = null;
        $reference = $tx->payment_reference;

        if (!empty($tx->payment_reference) && str_contains($tx->payment_reference, ':')) {
            [$method, $reference] = explode(':', $tx->payment_reference, 2);
        }

        $formattedLabel = $method ? "{$method} ({$reference})" : ($reference ?? '—');

        return array_merge($tx->toArray(), [
            'method' => $method,
            'reference' => $reference,
            'payment_method' => $method,
            'payment_reference' => $tx->payment_reference ?? $formattedLabel,
            'description' => $formattedLabel,
        ]);
    }
}