<?php

use App\Http\Controllers\Contacts\ContactAnalyticsController;
use App\Http\Controllers\Contacts\ContactFieldsController;
use App\Http\Controllers\Contacts\ContactImportController;
use App\Http\Controllers\Contacts\ContactsController;
use App\Http\Controllers\Contacts\ContactTagsController;
use App\Http\Controllers\Contacts\RoomContactsController;
use Illuminate\Support\Facades\Route;

/*
 * The host's contacts (every plan), signed in:
 *
 *   contacts.index          GET    /contacts                    the list: search, filters, sorting, pages
 *   contacts.store          POST   /contacts                    one added by hand
 *   contacts.export         GET    /contacts/export.csv         the list as it is filtered, as a spreadsheet
 *   contacts.import         POST   /contacts/import             a spreadsheet, with which column is what
 *   contacts.bulk           POST   /contacts/bulk               the ticked ones (or all that match): add or take off a tag, delete
 *   contacts.show           GET    /contacts/{contact}          one person: details, fields, tags, notes, what they did
 *   contacts.update         PUT    /contacts/{contact}
 *   contacts.destroy        DELETE /contacts/{contact}
 *   contacts.tags.index     GET    /contacts/tags               the tags: rename, colour, merge, delete
 *   contacts.tags.store     POST   /contacts/tags
 *   contacts.tags.update    PUT    /contacts/tags/{tag}
 *   contacts.tags.merge     POST   /contacts/tags/{tag}/merge   into another tag
 *   contacts.tags.destroy   DELETE /contacts/tags/{tag}
 *   contacts.fields.index   GET    /contacts/fields             the contact fields
 *   contacts.fields.store   POST   /contacts/fields
 *   contacts.fields.update  PUT    /contacts/fields/{field}
 *   contacts.fields.destroy DELETE /contacts/fields/{field}
 *   contacts.analytics      GET    /contacts/analytics          customer analytics (Starter): ?range, tag, meeting, source
 *
 *   meetings.crm            PUT    /meetings/{room}/contacts    a meeting's or webinar's Contacts step
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/contacts', [ContactsController::class, 'index'])->name('contacts.index');
    Route::post('/contacts', [ContactsController::class, 'store'])->middleware('throttle:60,1')->name('contacts.store');
    Route::get('/contacts/export.csv', [ContactsController::class, 'export'])->middleware('throttle:20,1')->name('contacts.export');
    Route::post('/contacts/import', [ContactImportController::class, 'store'])->middleware('throttle:10,1')->name('contacts.import');
    Route::post('/contacts/bulk', [ContactsController::class, 'bulk'])->middleware('throttle:60,1')->name('contacts.bulk');

    Route::get('/contacts/tags', [ContactTagsController::class, 'index'])->name('contacts.tags.index');
    Route::post('/contacts/tags', [ContactTagsController::class, 'store'])->middleware('throttle:60,1')->name('contacts.tags.store');
    Route::put('/contacts/tags/{tag}', [ContactTagsController::class, 'update'])->whereNumber('tag')->name('contacts.tags.update');
    Route::post('/contacts/tags/{tag}/merge', [ContactTagsController::class, 'merge'])->whereNumber('tag')->name('contacts.tags.merge');
    Route::delete('/contacts/tags/{tag}', [ContactTagsController::class, 'destroy'])->whereNumber('tag')->name('contacts.tags.destroy');

    Route::get('/contacts/fields', [ContactFieldsController::class, 'index'])->name('contacts.fields.index');
    Route::post('/contacts/fields', [ContactFieldsController::class, 'store'])->middleware('throttle:60,1')->name('contacts.fields.store');
    Route::put('/contacts/fields/{field}', [ContactFieldsController::class, 'update'])->whereNumber('field')->name('contacts.fields.update');
    Route::delete('/contacts/fields/{field}', [ContactFieldsController::class, 'destroy'])->whereNumber('field')->name('contacts.fields.destroy');

    Route::get('/contacts/analytics', [ContactAnalyticsController::class, 'index'])->name('contacts.analytics');

    Route::get('/contacts/{contact}', [ContactsController::class, 'show'])->whereNumber('contact')->name('contacts.show');
    Route::put('/contacts/{contact}', [ContactsController::class, 'update'])->whereNumber('contact')->name('contacts.update');
    Route::delete('/contacts/{contact}', [ContactsController::class, 'destroy'])->whereNumber('contact')->name('contacts.destroy');

    Route::put('/meetings/{room}/contacts', [RoomContactsController::class, 'save'])->whereNumber('room')->name('meetings.crm');
});
