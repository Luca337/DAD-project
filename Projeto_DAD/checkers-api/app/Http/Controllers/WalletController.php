<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaymentGatewayRequest;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Services\PaymentGatewayService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        }

        $userId = $request->user()->id;

        [$wallet, $transaction] = DB::transaction(function () use ($userId, $netCoins, $feeCoins, $validated) {
            $wallet = Wallet::firstOrCreate(['user_id' => $userId], ['balance' => 0]);
            $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            $lockedWallet->increment('balance', $netCoins);

            $tx = Transaction::create([
                'wallet_id' => $lockedWallet->id,
                'type' => 'deposit',
                'amount' => $netCoins,
                'platform_fee' => $feeCoins,
                'payment_reference' => "{$validated['type']}:{$validated['reference']}",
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
            'transaction' => $transaction,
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
        } catch (Throwable $e) {
            DB::transaction(function () use ($walletId, $grossCoinsRequired) {
                Wallet::whereKey($walletId)->lockForUpdate()->firstOrFail()->increment('balance', $grossCoinsRequired);
            });

            return response()->json([
                'message' => 'Erro inesperado ao contactar o gateway externo.',
            ], 502);
        }

        // Passo 3: Regista a transação financeira imutável
        $transaction = Transaction::create([
            'wallet_id' => $walletId,
            'type' => 'withdraw',
            'amount' => -$grossCoinsRequired,
            'platform_fee' => $feeCoins,
            'payment_reference' => "{$validated['type']}:{$validated['reference']}",
        ]);

        $wallet = Wallet::findOrFail($walletId);

        return response()->json([
            'message' => 'Levantamento efetuado com sucesso.',
            'coins_debited' => $grossCoinsRequired,
            'net_coins_withdrawn' => $netCoins,
            'euros_transferred' => $netEuros,
            'fee_retained_coins' => $feeCoins,
            'current_balance' => (float) $wallet->balance,
            'transaction' => $transaction,
            'gateway' => $gatewayResponse,
        ], 201);
    }
}
