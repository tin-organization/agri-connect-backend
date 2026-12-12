<?php

/*
 * Profile system settings (backend plan §1).
 * Avatar limits are added by BE-1.6.
 */
return [

    /*
     * Fields a user must fill in before actions with real-world consequences
     * (listing, contacting sellers, later buying/renting). Decision Q1: the same for every user.
     * Field names are the API names; `nid` counts as present when `nid_hash` is set.
     */
    'required_fields' => ['phone', 'nid', 'division', 'district', 'address_line'],

    'nid' => [
        // HMAC-SHA256 key for `users.nid_hash`. Separate from APP_KEY (which encrypts `nid_encrypted`).
        // Back up both; if either changes, stored NIDs can no longer be read or matched.
        'hash_key' => env('NID_HASH_KEY'),

        // Valid Bangladeshi NID lengths, in digits (old paper, smart card, birth-year formats).
        'lengths' => [10, 13, 17],
    ],

];
