<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\App;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\InternalCheckController;
use App\Http\Controllers\ResultController;
use App\Http\Controllers\AuthController;

// Locale switch
Route::get('/locale/{lang}', function (string $lang) {
    $lang = in_array($lang, ['id','en']) ? $lang : 'id';
    Session::put('locale', $lang);
    return back();
});

// Home page - redirect admin to admin dashboard
Route::get('/', function () {
    if (auth()->check() && auth()->user()->isAdmin()) {
        return redirect()->route('admin.dashboard');
    }
    return view('home');
});

Route::view('/cara-kerja-ai', 'how-ai-works')->name('ai');

// Certificate form routes - only for users, not admins
Route::middleware(['auth', 'user'])->group(function () {

    Route::get('/form', [CertificateController::class, 'create'])
        ->name('certificate.create');

    Route::post('/form', [CertificateController::class, 'store'])
        ->name('certificate.store');

    Route::post('/form/baca', [CertificateController::class, 'suggest'])
        ->middleware('throttle:20,1')
        ->name('certificate.suggest');
    
    Route::get('/history', [CertificateController::class, 'history'])
        ->name('certificate.history');

});

// Internal check - open to admins, students and guests
Route::get('/cek-internal', [InternalCheckController::class, 'create'])->name('internal.create');
Route::post('/cek-internal', [InternalCheckController::class, 'store'])->middleware('throttle:internal-check')->name('internal.store');
Route::get('/cek-internal/hasil/{token}', [InternalCheckController::class, 'show'])->name('internal.show');

// Results page

// Route::post('/certificate/store', [CertificateController::class, 'store'])->name('certificate.store');
Route::get('certificate/result/{id}', [CertificateController::class, 'showResult'])
    ->middleware('auth')
    ->name('result.show');

// Get certificate file URL for viewing (authenticated users can only view their own)
Route::middleware(['auth'])->group(function () {
    Route::get('certificate/{id}/file-url', [CertificateController::class, 'getCertificateFileUrl'])
        ->name('certificate.file-url');
    Route::get('certificate/{id}/file', [CertificateController::class, 'getCertificateFileProxy'])
        ->name('certificate.file-proxy');
    Route::get('certificate/{id}/highlight', [CertificateController::class, 'showHighlight'])
        ->name('certificate.highlight');
    Route::get('certificate/{id}/page', [CertificateController::class, 'showPage'])
        ->name('certificate.page');
});

// Register
Route::get('/register', [AuthController::class, 'showRegister'])
    ->name('register');

Route::post('/register', [AuthController::class, 'register'])
    ->name('register.store');

// Login
Route::get('/login', [AuthController::class, 'showLogin'])
    ->name('login');

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('login.store');

// Logout
Route::post('/logout', [AuthController::class, 'logout'])
    ->name('logout');


// Include backend routes
require __DIR__ . '/backend.php';

// Include admin routes
require __DIR__ . '/admin.php';
