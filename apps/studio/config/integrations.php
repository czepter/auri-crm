<?php

return [
    // One KEK per installation, never per studio. "base64:<32 bytes>" is
    // version 1; a rotation lists "2:base64:<new>,1:base64:<old>" until
    // integrations:rotate-key has re-encrypted every row.
    'kek' => env('INTEGRATIONS_KEK'),
];
