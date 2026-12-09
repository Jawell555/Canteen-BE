<?php

use App\Http\Controllers\Api\AdminAnnouncementController;
use App\Http\Controllers\Api\AdminCategoryController;
use App\Http\Controllers\Api\AdminMenuController;
use App\Http\Controllers\Api\AdminReportController;
use App\Http\Controllers\Api\AdminStaffController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CustomerProfileController;
use App\Http\Controllers\Api\FeedbackController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentSettingController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\StaffMenuController;
use App\Http\Controllers\Api\StaffOrderController;
use App\Http\Controllers\Api\SupportTicketController;
use App\Models\PaymentRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::prefix('v1')->group(function () {
    // Public media serving for uploaded menu and payment QR photos only (proofs require auth)
    Route::get('/media/{folder}/{filename}', function (string $folder, string $filename) {
        $safeName = basename($filename);
        $path = Storage::disk('public')->path($folder.'/'.$safeName);
        if (! is_file($path)) {
            abort(404);
        }

        return response()->file($path, [
            'Cache-Control' => 'public, max-age=31536000',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    })->where('folder', 'menu|payment')->where('filename', '[A-Za-z0-9._-]+');

    // Authenticated serving for uploaded GCash payment proof screenshots
    Route::get('/media/proofs/{filename}', function (Request $request, string $filename) {
        $safeName = basename($filename);
        $user = $request->user();

        if (! in_array($user->role, ['staff', 'admin'], true)) {
            $ownsProof = PaymentRecord::whereHas('order', fn ($q) => $q->where('user_id', $user->id))
                ->where('proof_image_url', 'like', '%/proofs/'.$safeName)
                ->exists();

            if (! $ownsProof) {
                abort(403, 'Unauthorized to view this payment proof.');
            }
        }

        $path = Storage::disk('public')->path('proofs/'.$safeName);
        if (! is_file($path)) {
            abort(404);
        }

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    })->middleware('auth:sanctum')->where('filename', '[A-Za-z0-9._-]+');

    Route::get('/payment/gcash-qr', [PaymentSettingController::class, 'showGcashQr']);

    // Authentication Routes
    Route::prefix('auth')->group(function () {
        Route::post('/register/send-otp', [AuthController::class, 'sendRegistrationOtp'])
            ->middleware('throttle:10,1');
        Route::post('/register', [AuthController::class, 'register'])
            ->middleware('throttle:10,1');
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware('throttle:10,1');
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])
            ->middleware('throttle:10,1');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])
            ->middleware('throttle:10,1');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    // Authenticated User Profile & Photo Storage (Customer, Staff, Admin)
    Route::prefix('profile')->middleware('auth:sanctum')->group(function () {
        Route::get('/', [ProfileController::class, 'show']);
        Route::patch('/', [ProfileController::class, 'update']);
        Route::put('/', [ProfileController::class, 'update']);
        Route::patch('/preferences', [ProfileController::class, 'updatePreferences']);
        Route::put('/preferences', [ProfileController::class, 'updatePreferences']);
        Route::post('/change-password', [ProfileController::class, 'changePassword'])
            ->middleware('throttle:10,1');
        Route::post('/photo', [ProfileController::class, 'uploadPhoto']);
        Route::delete('/photo', [ProfileController::class, 'deletePhoto']);
    });

    // In-App Notifications & Help/Support Tickets (All Authenticated Roles)
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read', [NotificationController::class, 'markRead']);

        Route::get('/support/tickets', [SupportTicketController::class, 'myTickets']);
        Route::post('/support/tickets', [SupportTicketController::class, 'store'])
            ->middleware('throttle:10,1');
    });

    // Menu Catalog Routes
    Route::prefix('menu')->group(function () {
        Route::get('/categories', [MenuController::class, 'categories']);
        Route::get('/items', [MenuController::class, 'items']);
    });

    // Orders & Checkout Routes
    Route::prefix('orders')->group(function () {
        Route::post('/checkout', [OrderController::class, 'checkout']);
        Route::get('/lookup', [OrderController::class, 'lookup']);
        Route::get('/{id}', [OrderController::class, 'show']);
    });

    // Staff Queue & Kitchen Fulfillment (Phase 4 - T022, T023)
    Route::prefix('staff')->middleware(['auth:sanctum', 'role:staff,admin'])->group(function () {
        Route::get('/orders', [StaffOrderController::class, 'index']);
        Route::patch('/orders/{id}/status', [StaffOrderController::class, 'updateStatus']);
        Route::patch('/orders/{id}/items', [StaffOrderController::class, 'updateItems']);
        Route::post('/orders/{id}/verify-payment', [StaffOrderController::class, 'verifyPayment']);
        Route::post('/orders/{id}/cancel', [StaffOrderController::class, 'cancel']);
        Route::patch('/menu/{id}/toggle-sold-out', [StaffMenuController::class, 'toggleSoldOut']);
    });

    // Admin Management & Reports (Phase 5 - T027, T028, T029)
    Route::prefix('admin')->middleware(['auth:sanctum', 'role:admin'])->group(function () {
        Route::get('/menu', [AdminMenuController::class, 'index']);
        Route::post('/menu', [AdminMenuController::class, 'store']);
        Route::post('/menu/reset-daily-stock', [AdminMenuController::class, 'resetDailyStock']);
        Route::post('/menu/{id}', [AdminMenuController::class, 'update']);
        Route::put('/menu/{id}', [AdminMenuController::class, 'update']);
        Route::patch('/menu/{id}', [AdminMenuController::class, 'update']);
        Route::patch('/menu/{id}/toggle-active', [AdminMenuController::class, 'toggleActive']);
        Route::delete('/menu/{id}', [AdminMenuController::class, 'destroy']);

        Route::get('/staff', [AdminStaffController::class, 'index']);
        Route::post('/staff', [AdminStaffController::class, 'store']);
        Route::put('/staff/{id}', [AdminStaffController::class, 'update']);
        Route::patch('/staff/{id}', [AdminStaffController::class, 'update']);
        Route::patch('/staff/{id}/toggle-active', [AdminStaffController::class, 'toggleActive']);

        Route::get('/categories', [AdminCategoryController::class, 'index']);
        Route::post('/categories', [AdminCategoryController::class, 'store']);
        Route::put('/categories/{id}', [AdminCategoryController::class, 'update']);
        Route::patch('/categories/{id}', [AdminCategoryController::class, 'update']);
        Route::delete('/categories/{id}', [AdminCategoryController::class, 'destroy']);

        Route::get('/reports/sales', [AdminReportController::class, 'sales']);
        Route::get('/transactions', [AdminReportController::class, 'transactions']);
        Route::get('/audit-logs', [AdminReportController::class, 'auditLogs']);
        Route::get('/feedback', [FeedbackController::class, 'adminIndex']);
        Route::post('/payment/gcash-qr', [PaymentSettingController::class, 'updateGcashQr']);

        Route::get('/announcements', [AdminAnnouncementController::class, 'index']);
        Route::post('/announcements', [AdminAnnouncementController::class, 'store']);
        Route::put('/announcements/{id}', [AdminAnnouncementController::class, 'update']);
        Route::patch('/announcements/{id}', [AdminAnnouncementController::class, 'update']);
        Route::delete('/announcements/{id}', [AdminAnnouncementController::class, 'destroy']);

        Route::get('/support/tickets', [SupportTicketController::class, 'adminIndex']);
        Route::patch('/support/tickets/{id}', [SupportTicketController::class, 'update']);
        Route::put('/support/tickets/{id}', [SupportTicketController::class, 'update']);
    });

    // Feedback & Reviews (Phase 6 - T035)
    Route::post('/feedback', [FeedbackController::class, 'store'])
        ->middleware('throttle:10,1');
    Route::get('/feedback/summary', [FeedbackController::class, 'summary']);

    // Customer Profile, Favorites & Persistent Cart
    Route::prefix('customer')->middleware('auth:sanctum')->group(function () {
        Route::get('/orders', [CustomerProfileController::class, 'orders']);
        Route::get('/favorites', [CustomerProfileController::class, 'favorites']);
        Route::post('/favorites/toggle', [CustomerProfileController::class, 'toggleFavorite']);
        Route::post('/favorites', [CustomerProfileController::class, 'toggleFavorite']);

        Route::get('/cart', [CartController::class, 'index']);
        Route::post('/cart/items', [CartController::class, 'store']);
        Route::post('/cart/merge', [CartController::class, 'merge']);
        Route::patch('/cart/items/{id}', [CartController::class, 'update']);
        Route::delete('/cart/items/{id}', [CartController::class, 'destroy']);
        Route::delete('/cart', [CartController::class, 'clear']);
    });
});
