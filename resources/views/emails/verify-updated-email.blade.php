@component('mail::message')
{{ __('Please verify your new email address for your A8 Time - Solidtime account.') }}

@component('mail::button', ['url' => $verificationUrl])
{{ __('Verify Email Address') }}
@endcomponent

{{ __('If you did not request this change, you may discard this email.') }}
@endcomponent
