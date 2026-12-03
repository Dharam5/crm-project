<?php
use Illuminate\Support\Facades\Route;use App\Http\Controllers\{MetaWebhookController,DograhWebhookController,WhatsappWebhookController};
Route::get('/webhooks/meta',[MetaWebhookController::class,'verify']);Route::post('/webhooks/meta',[MetaWebhookController::class,'receive']);Route::post('/webhooks/dograh',[DograhWebhookController::class,'receive']);

Route::get('/webhooks/whatsapp/{slug}',[WhatsappWebhookController::class,'verify']);
Route::post('/webhooks/whatsapp/{slug}',[WhatsappWebhookController::class,'receive']);
