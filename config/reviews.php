<?php

return [
    'auto_publish' => filter_var(env('REVIEWS_AUTO_PUBLISH', true), FILTER_VALIDATE_BOOLEAN),
];
