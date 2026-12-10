<?php

namespace App\Http\Controllers;

use App\Models\Webinar;
use App\Models\WebinarRegistration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class PublicWebinarController extends Controller
{
    public function index(Request $request)
    {
        $category = $request->query('category');
        $query = Webinar::where('status', '!=', 'draft')->orderBy('scheduled_at', 'asc');

        if ($category && $category !== 'all') {
            $query->where('category', $category);
        }

        $upcoming = (clone $query)->where('scheduled_at', '>=', now())->get();
        $past = (clone $query)->where('scheduled_at', '<', now())->latest('scheduled_at')->get();

        $categories = Webinar::where('status', '!=', 'draft')->distinct()->pluck('category');

        return view('public.webinars.index', compact('upcoming', 'past', 'categories', 'category'));
    }

    public function show(string $slug)
    {
        $webinar = Webinar::where('slug', $slug)->firstOrFail();
        $isRegistered = false;
        $userReg = null;

        if (Auth::check()) {
            $userReg = WebinarRegistration::where('webinar_id', $webinar->id)
                ->where('user_id', Auth::id())
                ->first();
            $isRegistered = (bool) $userReg;
        }

        $related = Webinar::where('id', '!=', $webinar->id)
            ->where('status', '!=', 'draft')
            ->latest()
            ->take(3)
            ->get();

        return view('public.webinars.show', compact('webinar', 'isRegistered', 'userReg', 'related'));
    }

    public function register(Request $request, string $slug)
    {
        $webinar = Webinar::where('slug', $slug)->firstOrFail();

        if (!$webinar->isSeatsAvailable()) {
            return back()->with('error', 'Sorry, this webinar has reached maximum capacity.');
        }

        $validated = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone_number' => ['nullable', 'string', 'max:30'],
            'organization' => ['nullable', 'string', 'max:255'],
        ]);

        $existing = WebinarRegistration::where('webinar_id', $webinar->id)
            ->where('email', $validated['email'])
            ->first();

        if ($existing) {
            return redirect()->route('webinars.show', $webinar->slug)
                ->with('info', "You are already registered for this webinar! Your Pass Code is: {$existing->access_code}");
        }

        $amountToPay = (float) ($webinar->price ?? 0);
        $user = Auth::user();

        if ($amountToPay > 0 && !$user) {
            return redirect()->route('login')
                ->with('info', 'Please sign in to register for paid webinars.');
        }

        // Debit and registration happen together. If registration
        // fails after the debit, the debit is refunded before the
        // customer is told anything (P1-45).
        $wallet = app(\App\Services\WalletService::class);
        $debitTxId = null;

        try {
            $registration = \Illuminate\Support\Facades\DB::transaction(function () use ($webinar, $validated, $user, $amountToPay, $wallet, &$debitTxId) {
                if ($amountToPay > 0) {
                    $debit = $wallet->debit($user, $amountToPay, 'Webinar: ' . $webinar->title);
                    if (!$debit['ok']) {
                        throw new \RuntimeException('debit_failed:' . ($debit['message'] ?? 'Payment could not be taken from your wallet.'));
                    }
                    $debitTxId = $debit['txId'];
                }

                $registration = WebinarRegistration::create([
                    'webinar_id' => $webinar->id,
                    'user_id' => $user?->id,
                    'full_name' => $validated['full_name'],
                    'email' => $validated['email'],
                    'phone_number' => $validated['phone_number'] ?? null,
                    'organization' => $validated['organization'] ?? null,
                    'status' => 'confirmed',
                    'amount_paid' => $amountToPay,
                ]);

                if ($debitTxId) {
                    $wallet->markTransactionSuccess($debitTxId);
                }

                return $registration;
            });
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'debit_failed:')) {
                return back()->with('error', substr($e->getMessage(), strlen('debit_failed:')) . ' This webinar costs ₦' . number_format($amountToPay, 2) . '.');
            }
            return $this->registrationFailed($wallet, $user, $amountToPay, $webinar, $debitTxId, $e);
        } catch (\Throwable $e) {
            return $this->registrationFailed($wallet, $user, $amountToPay, $webinar, $debitTxId, $e);
        }

        $emailQueued = false;
        try {
            \Illuminate\Support\Facades\Mail::to($registration->email)
                ->queue(new \App\Mail\WebinarRegistrationConfirmation($registration));
            $emailQueued = true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Failed to queue webinar registration email: ' . $e->getMessage());
        }

        $message = "Registration confirmed. Your access pass code is {$registration->access_code}.";
        $message .= $emailQueued
            ? ' A confirmation email is on its way to ' . $registration->email . '.'
            : ' We could not email your confirmation, so keep this access code safe.';

        return redirect()->route('webinars.show', $webinar->slug)
            ->with('success', $message);
    }

    private function registrationFailed($wallet, $user, float $amountToPay, Webinar $webinar, ?string $debitTxId, \Throwable $e)
    {
        \Illuminate\Support\Facades\Log::error('Webinar registration failed: ' . $e->getMessage());

        if ($amountToPay > 0 && $user && $debitTxId) {
            // The DB transaction rolled the debit back with the failed
            // registration. If a debit row still exists (it should
            // not), refund it through the one refund path and only
            // claim the refund when it verifiably posted.
            $debitStillExists = \App\Models\Transaction::where('transaction_id', $debitTxId)
                ->where('status', '!=', 'refunded')
                ->exists();
            if ($debitStillExists) {
                $refunded = $wallet->failAndRefund($user, $amountToPay, 'Webinar: ' . $webinar->title, $debitTxId);
                if (!$refunded) {
                    return back()->with('error', 'Registration could not be completed and your refund needs manual attention. Please contact support with reference ' . $debitTxId . '.');
                }
                return back()->with('error', 'Registration could not be completed. Your payment has been refunded to your wallet.');
            }
            return back()->with('error', 'Registration could not be completed. You have not been charged.');
        }

        return back()->with('error', 'Registration could not be completed. Please try again.');
    }
}
