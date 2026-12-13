<?php

/*
 * Messaging settings (backend plan §3, decisions E1–E11, MQ1–MQ5).
 * The frontend keeps the same values in src/constants (keep them in step).
 */
return [

    /*
     * Attachments (decisions Q6, R2, R3, E10). Files arrive encrypted, so the server can only
     * check their number and size; `types` is checked in the browser (sender and receiver).
     * `overhead_bytes` allows for the encryption added to each file (AES-GCM tag and header).
     */
    'attachments' => [
        'folder' => env('CLOUDINARY_UPLOAD_MESSAGES', 'messages'),
        'types' => ['png', 'jpg', 'jpeg', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx'],
        'max_kb' => 5120,
        'overhead_bytes' => 1024,
        'max_files' => 5,
    ],

    // Messages per page (`limit`) in a chat.
    'page_size' => 30,
    'max_page_size' => 100,

    // Chats per page (`per_page`) in the contact list.
    'inbox_per_page' => 20,
    'inbox_max_per_page' => 50,

    // Message text length, checked in the browser before encrypting; the server can only cap
    // the size of the encrypted content (text, attachment keys and names, base64).
    'max_text_length' => 5000,
    'max_ciphertext_chars' => 100000,

    // Edits and deletions returned at most per `messages/changes` call.
    'changes_limit' => 200,

    // Editing and deleting (decisions MQ3, E6).
    'edit_window_minutes' => 15,
    'delete_for_everyone_minutes' => 60,

    // Pinned chats per user (MQ4).
    'max_pinned' => 3,

    // Online status (E7): "online" = active within this many minutes;
    // users.last_active_at is written at most once per `last_active_every_seconds`.
    'online_window_minutes' => 2,
    'last_active_every_seconds' => 60,

    /*
     * Recovery PIN (decisions E2, MQ1). The server never sees the PIN: `digits_only` and
     * `min_length` are enforced in the browser. After `max_attempts` wrong tries the backup
     * is locked for `lock_minutes`, and each further lock lasts twice as long as the previous one,
     * up to `lock_max_minutes` (24 hours, owner 2026-12-13). A correct PIN resets the count.
     */
    'pin' => [
        'digits_only' => true,
        'min_length' => 6,
        'max_attempts' => 5,
        'lock_minutes' => 60,
        'lock_max_minutes' => 1440,
    ],

    /*
     * How the browser turns the PIN into keys (plan §3.11): PBKDF2-SHA-256 with the stored salt
     * gives 64 bytes; the first 32 encrypt the private key, the last 32 are sent as `pin_check`.
     */
    'kdf' => [
        'algorithm' => 'PBKDF2',
        'hash' => 'SHA-256',
        'min_iterations' => 600000,
        'max_iterations' => 10000000,
    ],

    /*
     * Second layer of encryption on stored PIN backups (plan §3.11). Separate from APP_KEY.
     * Back it up and never change it, or every user has to reset their messaging keys.
     */
    'backup_key' => env('MESSAGING_BACKUP_KEY'),

    // Rate limits (plan §3.10), per user; the unlock limit is also per IP.
    'rate_limits' => [
        'messages_per_minute' => 60,
        'conversations_per_hour' => 10,
        'key_unlock_per_hour' => 10,
        'key_unlock_per_hour_per_ip' => 30,
    ],

];
