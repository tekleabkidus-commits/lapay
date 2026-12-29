@include('errors.plain', ['title' => $exception->getStatusCode() === 503 ? 'We are back in a few minutes' : 'Something went wrong', 'text' => 'Please try again in a moment.'])
