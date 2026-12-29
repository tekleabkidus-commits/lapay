@include('errors.plain', ['title' => $exception->getStatusCode() === 404 ? 'This page does not exist' : 'This is not possible', 'text' => 'Please check the address.'])
