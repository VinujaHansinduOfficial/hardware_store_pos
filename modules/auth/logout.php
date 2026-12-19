<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::logout();
redirect(BASE_URL . '/modules/auth/login.php');
