<?php

/*
|--------------------------------------------------------------------------
| Platform / operating-mode configuration
|--------------------------------------------------------------------------
| This platform runs as an operator-managed agency, not self-serve SaaS.
| Clients are onboarded from the /admin operator console. Public signup is
| disabled by default; flip SELF_SERVE_SIGNUP=true to re-open registration.
*/

return [

    // When false, GET/POST /register 404 and the "create account" link is hidden.
    'self_serve_signup' => (bool) env('SELF_SERVE_SIGNUP', false),

];
