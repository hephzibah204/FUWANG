<?php

return [
    'validation' => 'Some information is missing or incorrect. Please review the highlighted fields and try again.',
    'authentication' => 'Your session has expired or you are not logged in. Please log in to continue.',
    'authorization' => 'You do not have the required permissions to access this resource.',
    'not_found' => 'We could not find the page or resource you were looking for. It may have been moved or deleted.',
    'method_not_allowed' => 'This action is not supported. Please check the request and try again.',
    'too_many_requests' => 'You are making requests too quickly. Please wait a moment before trying again.',
    'service_unavailable' => 'Our system is currently undergoing maintenance or experiencing high traffic. Please try again in a few minutes.',
    'server_error' => 'Something went wrong on our end. Please try again later, or contact support if it keeps happening.',
    // Used only when AdminErrorNotifier actually queued (or had
    // just queued) the admin email for this error.
    'server_error_notified' => 'Something went wrong on our end. The admin has been notified by email. Please try again later.',
    'invalid_json' => 'The data submitted was incorrectly formatted. Please ensure your request uses valid JSON and try again.',
    'invalid_segment_json' => 'The segment data is not a valid JSON structure. Please verify the format and try again.',
    'bad_request' => 'We could not process your request due to missing or invalid information. Please verify your input and try again.',
];
