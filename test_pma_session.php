<?php
session_start();
session_decode(file_get_contents('C:/xampp/tmp/sess_kduu20os599okgliuc5h0rc7lb'));
echo "KEYS: " . implode(', ', array_keys($_SESSION)) . "\n";
if (isset($_SESSION['cache'])) {
    echo "CACHE KEYS: " . implode(', ', array_keys($_SESSION['cache'])) . "\n";
}
if (isset($_SESSION['two_factor_check'])) {
    echo "two_factor_check: " . var_export($_SESSION['two_factor_check'], true) . "\n";
}
if (isset($_SESSION['encryption_key'])) {
    echo "encryption_key hex: " . bin2hex($_SESSION['encryption_key']) . "\n";
}

