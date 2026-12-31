<?php

use App\Http\Controllers\Bookings\BookingPagesController;
use App\Http\Controllers\Bookings\CalendarLinkController;
use App\Http\Controllers\Bookings\PublicBookingController;
use Illuminate\Support\Facades\Route;

/*
 * Booking pages (paid plans). The host's side, signed in:
 *
 *   bookings.index    GET    /bookings                    pages + upcoming bookings
 *   bookings.create   GET    /bookings/pages/create       a new booking page
 *   bookings.store    POST   /bookings/pages
 *   bookings.edit     GET    /bookings/pages/{page}/edit
 *   bookings.update   PUT    /bookings/pages/{page}
 *   bookings.destroy  DELETE /bookings/pages/{page}
 *   bookings.cancel   POST   /bookings/{booking}/cancel   the host cancels a booking
 *   bookings.calendar.*        /bookings/calendar           the host's Google Calendar: connect, callback (an
 *                                                           address an admin pastes into Google: never change it),
 *                                                           update (skip busy times, add bookings), destroy
 *
 * The public side, no login, never in search:
 *
 *   book.show    GET  /book/{slug}                  the booking page (times in the visitor's time zone)
 *   book.slots   GET  /book/{slug}/slots            free starts, UTC ms
 *   book.store   POST /book/{slug}                  book a time
 *   book.manage  GET  /book/manage/{token}          the booker's page: when, join link, calendar, cancel
 *   book.cancel  POST /book/manage/{token}/cancel
 *   book.ics     GET  /book/manage/{token}/ics
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/bookings', [BookingPagesController::class, 'index'])->name('bookings.index');
    Route::get('/bookings/pages/create', [BookingPagesController::class, 'create'])->name('bookings.create');
    Route::post('/bookings/pages', [BookingPagesController::class, 'store'])->middleware('throttle:30,1')->name('bookings.store');
    Route::get('/bookings/pages/{page}/edit', [BookingPagesController::class, 'edit'])->whereNumber('page')->name('bookings.edit');
    Route::put('/bookings/pages/{page}', [BookingPagesController::class, 'update'])->whereNumber('page')->name('bookings.update');
    Route::delete('/bookings/pages/{page}', [BookingPagesController::class, 'destroy'])->whereNumber('page')->name('bookings.destroy');
    Route::post('/bookings/{booking}/cancel', [BookingPagesController::class, 'cancel'])->whereNumber('booking')->name('bookings.cancel');
    Route::get('/bookings/calendar/connect', [CalendarLinkController::class, 'connect'])->middleware('throttle:20,1')->name('bookings.calendar.connect');
    Route::get('/bookings/calendar/callback', [CalendarLinkController::class, 'callback'])->middleware('throttle:20,1')->name('bookings.calendar.callback');
    Route::put('/bookings/calendar', [CalendarLinkController::class, 'update'])->name('bookings.calendar.update');
    Route::delete('/bookings/calendar', [CalendarLinkController::class, 'destroy'])->name('bookings.calendar.destroy');
});

Route::middleware('noindex')->prefix('book')->group(function () {
    Route::get('/manage/{token}', [PublicBookingController::class, 'manage'])->where('token', '[A-Za-z0-9]{40}')->name('book.manage');
    Route::post('/manage/{token}/cancel', [PublicBookingController::class, 'cancel'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('book.cancel');
    Route::get('/manage/{token}/ics', [PublicBookingController::class, 'ics'])->where('token', '[A-Za-z0-9]{40}')->name('book.ics');

    Route::get('/{slug}', [PublicBookingController::class, 'show'])->where('slug', '[A-Za-z0-9\-]{3,60}')->name('book.show');
    Route::get('/{slug}/slots', [PublicBookingController::class, 'slots'])->where('slug', '[A-Za-z0-9\-]{3,60}')->middleware('throttle:120,1')->name('book.slots');
    Route::post('/{slug}', [PublicBookingController::class, 'store'])->where('slug', '[A-Za-z0-9\-]{3,60}')->middleware('throttle:10,1')->name('book.store');
});
