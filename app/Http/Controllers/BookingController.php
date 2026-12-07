<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Flight;
use App\Models\Seat;
use App\Models\MileTransaction;
use App\Models\PetBooking;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;

class BookingController extends Controller
{

    public function store(Request $request)
    {

        if (!Auth::check()) {
            return redirect()->route('login')
                ->with('error', 'Для бронирования нужно войти в аккаунт.');
        }

        $user = Auth::user();

        if (!$user->hasCompletePassport()) {
            return redirect()->route('profile', ['tab' => 'tabPassport'])
                ->with('error', 'Сначала заполните паспортные данные в личном кабинете.');
        }

        $hasPet = $request->boolean('has_pet');
        $rules = [
            'flight_id' => ['required', 'exists:flights,id'],
            'seat_id' => ['required', 'exists:seats,id'],
        ];

        if ($hasPet) {
            $rules['pet_transport_type'] = ['required', 'in:cabin,seat,hold,guide'];
            $rules['pet_type'] = ['required', 'in:dog,cat,bird,other'];
            $rules['pet_name'] = ['required', 'string', 'max:100'];
            $rules['pet_breed'] = ['nullable', 'string', 'max:100'];
            $rules['pet_weight'] = ['required', 'numeric', 'min:0.1', 'max:50'];
            $rules['pet_carrier_dimensions'] = ['nullable', 'string', 'max:50'];
            $rules['pet_vet_passport_number'] = ['required', 'string', 'max:50'];
        }

        $validated = $request->validate($rules);

        $flight = Flight::findOrFail($validated['flight_id']);
        $seat = Seat::findOrFail($validated['seat_id']);

        if ($seat->flight_id !== $flight->id) {
            return back()->with('error', 'Это место не относится к выбранному рейсу.');
        }

        if ($hasPet) {
            $transportType = $validated['pet_transport_type'];
            $weight = (float)$validated['pet_weight'];

            if ($transportType === 'cabin' && $weight > 8.0) {
                return back()->withInput()->with('error', 'Для перевозки в салоне вес с переноской должен быть не больше 8 кг.');
            }

            if ($transportType === 'seat' && $weight > 15.0) {
                return back()->withInput()->with('error', 'Для отдельного кресла вес контейнера должен быть не больше 15 кг.');
            }

            $seatRow = (int)preg_replace('/\D/', '', $seat->seat_number);
            if (in_array($seatRow, [7, 8])) {
                return back()->withInput()->with('error', 'С животными нельзя выбрать места у аварийного выхода (7-8 ряд).');
            }

            if ($transportType === 'seat') {
                $seatLetter = strtoupper(preg_replace('/[^a-zA-Z]/', '', $seat->seat_number));
                if (!in_array($seatLetter, ['A', 'D', 'F'])) {
                    return back()->withInput()->with('error', 'Для питомца на отдельном кресле подходят только места у окна (A, D или F).');
                }
            }
        }

        if ($flight->status !== 'scheduled' || $flight->departure_time <= now()) {
            return back()->with('error', 'Этот рейс уже недоступен для бронирования.');
        }

        return DB::transaction(function () use ($user, $flight, $seat, $hasPet, $validated) {

            $isOccupied = Booking::where('seat_id', $seat->id)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->exists();

            if ($isOccupied) {
                return back()->with('error', 'Это место уже занято, выберите другое.');
            }

            if ($hasPet) {
                $transportType = $validated['pet_transport_type'];
                if (in_array($transportType, ['cabin', 'seat'])) {
                    $cabinLimit = $flight->pet_cabin_quota ?? 4;
                    if ($flight->availablePetCabinQuota() <= 0) {
                        return back()->with('error', "Места для животных в салоне закончились (максимум {$cabinLimit}).");
                    }
                } elseif ($transportType === 'hold') {
                    $holdLimit = $flight->pet_hold_quota ?? 3;
                    if ($flight->availablePetHoldQuota() <= 0) {
                        return back()->with('error', "Места для животных в багаже закончились (максимум {$holdLimit}).");
                    }
                }
            }

            do {
                $bookingNumber = 'BK-' . strtoupper(Str::random(5));
            } while (Booking::where('booking_number', $bookingNumber)->exists());

            $extraPrice = 0;
            if ($seat->seat_class === 'comfort') {
                $extraPrice = 2000;
            } elseif ($seat->seat_class === 'business') {
                $extraPrice = 6000;
            }

            $petFee = 0;
            if ($hasPet) {
                $transportType = $validated['pet_transport_type'];
                if ($transportType === 'cabin') {
                    $petFee = 2500;
                } elseif ($transportType === 'hold') {
                    $petFee = 4000;
                } elseif ($transportType === 'seat') {
                    $petFee = $flight->price;
                }
            }

            $finalPrice = $flight->price + $extraPrice + $petFee;

            $booking = Booking::create([
                'user_id' => $user->id,
                'flight_id' => $flight->id,
                'seat_id' => $seat->id,
                'booking_number' => $bookingNumber,
                'booking_class' => $seat->seat_class,
                'price' => $finalPrice,
                'passenger_name' => $user->name,
                'passenger_surname' => $user->surname,
                'passport_series' => $user->passport_series,
                'passport_number' => $user->passport_number,
                'status' => 'active',
                'expires_at' => Carbon::now()->addHours(24),
                'extension_count' => 0,
                'receipt_path' => null,
            ]);

            if ($hasPet) {
                PetBooking::create([
                    'booking_id' => $booking->id,
                    'user_id' => $user->id,
                    'transport_type' => $validated['pet_transport_type'],
                    'pet_type' => $validated['pet_type'],
                    'pet_name' => $validated['pet_name'],
                    'breed' => $validated['pet_breed'] ?? null,
                    'weight' => $validated['pet_weight'],
                    'carrier_dimensions' => $validated['pet_carrier_dimensions'] ?? '44x30x26',
                    'vet_passport_number' => $validated['pet_vet_passport_number'],
                    'rabies_vaccinated' => true,
                    'service_fee' => $petFee,
                    'status' => 'confirmed',
                ]);
            }

            $successMsg = $hasPet
                ? "Бронь {$booking->booking_number} с питомцем ({$validated['pet_name']}) создана! Цена зафиксирована на 24 часа."
                : "Бронь {$booking->booking_number} создана! Цена зафиксирована на 24 часа.";

            return redirect()->route('profile')->with('success', $successMsg);
        });
    }

    public function upgrade(Booking $booking)
    {
        $user = Auth::user();

        if ($booking->user_id !== $user->id) {
            abort(403, 'Доступ к чужому бронированию запрещен.');
        }

        $booking->syncExpiredStatus();
        if ($booking->status !== 'active' || $booking->expires_at <= now()) {
            return back()->with('error', 'Повысить класс можно только для активной брони.');
        }

        if ($booking->booking_class !== 'economy') {
            return back()->with('error', 'Апгрейд доступен только для эконом-класса.');
        }

        $upgradeCost = 2000;

        if ($user->miles < $upgradeCost) {
            return back()->with('error', "Недостаточно миль. Требуется {$upgradeCost} миль, ваш баланс: {$user->miles}.");
        }

        $occupiedSeatIds = Booking::where('flight_id', $booking->flight_id)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->pluck('seat_id')
            ->toArray();

        $comfortSeat = Seat::where('flight_id', $booking->flight_id)
            ->where('seat_class', 'comfort')
            ->whereNotIn('id', $occupiedSeatIds)
            ->first();

        if (!$comfortSeat) {
            return back()->with('error', 'Свободных мест в классе Комфорт на этом рейсе уже нет.');
        }

        DB::transaction(function () use ($user, $booking, $comfortSeat, $upgradeCost) {

            $user->decrement('miles', $upgradeCost);

            $booking->update([
                'booking_class' => 'comfort',
                'seat_id' => $comfortSeat->id,
            ]);

            MileTransaction::create([
                'user_id' => $user->id,
                'booking_id' => $booking->id,
                'type' => 'upgrade',
                'amount' => -$upgradeCost,
                'description' => "Апгрейд класса обслуживания Эконом → Комфорт (бронь {$booking->booking_number}, место {$comfortSeat->seat_number})",
            ]);
        });

        return back()->with('success', "Класс повышен до Комфорт! Новое место: {$comfortSeat->seat_number}, списано {$upgradeCost} миль.");
    }

    public function extend(Booking $booking)
    {
        $user = Auth::user();

        if ($booking->user_id !== $user->id) {
            abort(403, 'Доступ к чужому бронированию запрещен.');
        }

        $booking->syncExpiredStatus();
        if ($booking->status !== 'active' || $booking->expires_at <= now()) {
            return back()->with('error', 'Продлить можно только активную бронь.');
        }

        if ($booking->extension_count >= 1) {
            return back()->with('error', 'Эту бронь уже продлевали (доступно только 1 продление).');
        }

        $extensionCost = 500;

        if ($user->miles < $extensionCost) {
            return back()->with('error', "Не хватает миль. Нужно {$extensionCost}, у вас {$user->miles}.");
        }

        DB::transaction(function () use ($user, $booking, $extensionCost) {

            $user->decrement('miles', $extensionCost);

            $newExpiresAt = Carbon::parse($booking->expires_at)->addHours(24);
            $booking->update([
                'expires_at' => $newExpiresAt,
                'extension_count' => $booking->extension_count + 1,
            ]);

            MileTransaction::create([
                'user_id' => $user->id,
                'booking_id' => $booking->id,
                'type' => 'extension',
                'amount' => -$extensionCost,
                'description' => "Продление срока действия бронирования {$booking->booking_number} на 24 часа",
            ]);
        });

        return back()->with('success', "Бронь продлена на 24 часа! Списано {$extensionCost} миль.");
    }

    public function cancel(Booking $booking)
    {
        $user = Auth::user();

        if ($booking->user_id !== $user->id && !$user->isAdmin()) {
            abort(403, 'Вы можете отменять только собственные бронирования.');
        }

        $booking->syncExpiredStatus();
        if ($booking->status !== 'active') {
            return back()->with('error', 'Отменить можно только активную бронь.');
        }

        $booking->update([
            'status' => 'cancelled',
        ]);

        return back()->with('success', "Бронь {$booking->booking_number} отменена.");
    }

    public function downloadReceipt(Booking $booking)
    {
        $pdf = $this->prepareReceiptPdf($booking, 'Вы можете скачивать квитанции только собственных бронирований.');

        $fileName = "receipt_{$booking->booking_number}.pdf";
        $directory = 'receipts';

        if (!Storage::disk('public')->exists($directory)) {
            Storage::disk('public')->makeDirectory($directory);
        }

        $pdfContent = $pdf->output();

        $storagePath = "{$directory}/{$fileName}";
        Storage::disk('public')->put($storagePath, $pdfContent);

        $booking->update(['receipt_path' => "storage/{$storagePath}"]);

        return response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="Aether_Airways_' . $booking->booking_number . '.pdf"',
        ]);
    }

    public function viewReceipt(Booking $booking)
    {
        $pdf = $this->prepareReceiptPdf($booking, 'Вы можете просматривать квитанции только собственных бронирований.');

        return $pdf->stream("Aether_Airways_{$booking->booking_number}.pdf");
    }

    private function prepareReceiptPdf(Booking $booking, string $forbiddenMessage)
    {
        $user = Auth::user();

        if ($booking->user_id !== $user->id && !$user->isAdmin()) {
            abort(403, $forbiddenMessage);
        }

        $booking->load(['flight', 'seat', 'user']);

        return Pdf::loadView('receipts.pdf', compact('booking'))
            ->setPaper('a4', 'portrait');
    }
}
