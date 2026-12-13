<?php

namespace App\Enums;

/**
 * Message types (backend plan §3.1).
 * `system` messages are written by the server in plain text; `call` is reserved for later (Q7).
 */
enum MessageType: string
{
    use HasValues;

    case TEXT = 'text';
    case ATTACHMENT = 'attachment';
    case SYSTEM = 'system';
    case CALL = 'call';
}
