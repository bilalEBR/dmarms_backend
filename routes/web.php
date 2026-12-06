
<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'message' => 'DMARMS Backend API is running successfully!',
        'status' => 'success'
    ]);
});
