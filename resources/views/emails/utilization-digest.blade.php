@component('mail::message')
# {{ __('Weekly utilization') }}

{{ __(':organization, week of :week.', ['organization' => $organizationName, 'week' => $weekLabel]) }}

**{{ __('Team utilization') }}:** {{ $teamUtilization }} ({{ __('target') }} {{ $teamTarget }}) · {{ $teamBillable }} {{ __('billable of') }} {{ $teamCapacity }} {{ __('capacity') }}

@if(count($people) > 0)
## {{ __('Last week per person') }}

@component('mail::table')
| {{ __('Person') }} | {{ __('Billable') }} | {{ __('Capacity') }} | {{ __('Utilized') }} | {{ __('Target') }} | {{ __('Points') }} |
|:--|--:|--:|--:|--:|--:|
@foreach($people as $person)
| {{ $person['name'] }} | {{ $person['billable'] }} | {{ $person['capacity'] }} | {{ $person['utilization'] }} | {{ $person['target'] }} | {{ $person['variance'] }} |
@endforeach
@endcomponent
@endif

## {{ __('Under target') }}

@if(count($underTarget) > 0)
@foreach($underTarget as $line)
- {{ $line }}
@endforeach
@else
{{ __('Nobody was more than 10 points under target last week.') }}
@endif

## {{ __('Bench, next 4 weeks') }} ({{ $benchLabel }})

@if(count($bench) > 0)
@foreach($bench as $line)
- {{ $line }}
@endforeach
@else
{{ __('Nobody is planned more than 10 points under target.') }}
@endif

@if(count($caps) > 0)
## {{ __('Contract caps, :month', ['month' => $monthLabel]) }}

@foreach($caps as $line)
- {{ $line }}
@endforeach
@endif

@component('mail::button', ['url' => $reportUrl])
{{ __('Open the utilization report') }}
@endcomponent

{{ __('You get this email because the weekly utilization email is turned on for :organization. Owners and admins can turn it off in the organization settings.', ['organization' => $organizationName]) }}
@endcomponent
