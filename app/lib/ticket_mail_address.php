<?php
/** Mail address checks shared by portal ticket creation and staff replies. */
declare(strict_types=1);

/** Addresses that are machines, not people. Mail-loop protection: they are never written to. */
function ticket_machine_address(string $email): bool
{
    return preg_match('/^(mailer-daemon|postmaster|no-?reply|donotreply|bounce[s]?|autoreply)@/i', $email) === 1;
}

/** A requester's address must fit mail_queue.to_addr in full. */
function ticket_requester_address(mixed $value): ?string
{
    if (! is_string($value)) return null;
    $email = trim($value);
    return strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        && ! ticket_machine_address($email) ? $email : null;
}
