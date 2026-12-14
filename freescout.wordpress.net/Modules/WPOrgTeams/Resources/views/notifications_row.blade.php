<tr id="wporgteams-notifications" data-after-event="{{ App\Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME }}">
	<td>
		@if ( $person )
			{{ __( 'A conversation is assigned to one of :person’s teams', array( 'person' => $person ) ) }}
		@else
			{{ __( 'A conversation is assigned to one of my teams' ) }}
		@endif
	</td>
	@foreach ( array( App\Subscription::MEDIUM_EMAIL => 'email', App\Subscription::MEDIUM_BROWSER => 'browser', App\Subscription::MEDIUM_MOBILE => 'mobile' ) as $medium => $column )
		<td class="subs-cb subscriptions-{{ $column }}"><input type="checkbox" @include( 'users/is_subscribed', array( 'medium' => $medium, 'event' => $event ) ) name="{{ $subscriptions_formname }}[{{ $medium }}][]" value="{{ $event }}" @if ( App\Subscription::MEDIUM_MOBILE === $medium && ! $mobile_available ) disabled="disabled" @endif></td>
	@endforeach
	@action( 'notifications_table.td', $event, $subscriptions_formname, $subscriptions )
</tr>
