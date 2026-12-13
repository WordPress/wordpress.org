@extends('layouts.app')

@php
	$name         = $user->getFullName();
	$headings     = $list->headings( $is_viewer ? null : $name );
	$descriptions = $list->descriptions( $name );
	$title        = $folder->getTypeName() . ' - ' . $mailbox->name;
@endphp

@section('title', $folder->active_count ? '(' . (int) $folder->active_count . ') ' . $title : $title)

@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

@section('sidebar')
	@include('partials/sidebar_menu_toggle')
	@include('mailboxes/sidebar_menu_view')
@endsection

@section('content')
<div class="wporg-worklist" data-worklist="{{ $list->key }}">
	<form class="wporg-worklist-toolbar" method="GET" action="{{ $list->url( (int) $mailbox->id ) }}">
		<label for="wporg-worklist-user">{{ $list->member_label() }}</label>
		<select id="wporg-worklist-user" name="user" class="form-control input-sm wporg-worklist-filter">
			@foreach ( $reviewers as $reviewer )
				<option value="{{ $reviewer->id }}" @if ( (int) $reviewer->id === (int) $user->id ) selected @endif>{{ $reviewer->getFullName() }}</option>
			@endforeach
		</select>
		@if ( $tags )
			<label for="wporg-worklist-tag">{{ __( 'Tag' ) }}</label>
			<select id="wporg-worklist-tag" name="tag" class="form-control input-sm wporg-worklist-filter">
				<option value="">{{ __( 'All tags' ) }}</option>
				@foreach ( $tags as $tag_id => $tag_option )
					<option value="{{ $tag_id }}" @if ( (int) $tag_id === (int) $tag ) selected @endif>{{ $tag_option['name'] }} ({{ $tag_option['count'] }})</option>
				@endforeach
			</select>
		@endif
		<noscript><button type="submit" class="btn btn-default btn-sm">{{ __( 'Show' ) }}</button></noscript>
		<span class="wporg-worklist-scope text-help">{{ __( 'Open and pending conversations assigned to :team.', array( 'team' => $list->team ) ) }}</span>
	</form>

	{{-- In Worklist::PAGE_SECTIONS' order: the ones that need someone and those the member is mentioned in when they have any, then the ones they're participating in. --}}
	@foreach ( $sections as $section => $conversations )
		@php
			// Conversations someone is participating in can be changed together, with FreeScout's own bulk actions.
			$selectable = 'participating' === $section && $conversations;
		@endphp
		<section class="wporg-worklist-section" data-section="{{ $section }}" aria-labelledby="wporg-worklist-{{ $section }}">
			<div class="wporg-worklist-section-header">
				<h2 class="wporg-worklist-heading" id="wporg-worklist-{{ $section }}">
					{{ $headings[ $section ] }}
					<span class="wporg-worklist-count">{{ count( $conversations ) }}</span>
				</h2>
				@if ( isset( $open[ $section ] ) && $conversations )
					@php
						$open_buttons = array(
							'oldest'   => array(
								'label' => __( 'Open Oldest First' ),
								'title' => __( 'Opens the active ones that waited :hours hours or more in new tabs, the longest waiting first.', array( 'hours' => \Modules\WPOrgPluginReview\Services\OpenOrder::MIN_AGE_HOURS ) ),
							),
							'progress' => array(
								'label' => __( 'Open Progress Based' ),
								'title' => __( 'Opens the active ones in new tabs, the longest waiting first, after waiting longer the more the team replied to them.' ),
							),
						);
					@endphp
					{{--
						Opens the active ones in new tabs, a group at a time: each button's own, or with its +1 and +2, the next groups in the same order,
						whose URLs the header copies on their own. Hovering or focusing a button marks which, in order. Clicking one also copies the download
						URLs of the ones it opened, once their tabs have loaded them.
					--}}
					<div class="wporg-worklist-open" data-strings="{{ json_encode( array( 'blocked' => __( 'Your browser blocked :count of the tabs. Allow pop-ups for this site, then try again.' ) ) ) }}">
						{{-- Only the orders the section is opened in, as Worklist::OPENABLE_SECTIONS says. --}}
						@foreach ( array_intersect_key( $open_buttons, $open[ $section ] ) as $order => $open_button )
							@php
								$groups = $open[ $section ][ $order ];
							@endphp
							<div class="btn-group wporg-worklist-open-group" role="group" aria-label="{{ $open_button['label'] }}">
								<button type="button" class="btn btn-default btn-sm wporg-worklist-open-button" data-conversations="{{ implode( ',', $groups[0] ) }}" title="{{ $open_button['title'] }}" @if ( ! $groups[0] ) disabled @endif>
									{{ $open_button['label'] }} <span class="wporg-worklist-open-count">{{ count( $groups[0] ) }}</span>
								</button>
								@for ( $group = 1; $group < count( $groups ); $group++ )
									@php
										$previous   = 1 === $group ? $open_button['label'] : '+' . ( $group - 1 );
										$next_label = __( ':button, group +:group', array( 'button' => $open_button['label'], 'group' => $group ) );
										$next_title = $groups[ $group ]
											? __( 'Opens the next :count in new tabs, after those of :previous, in the same order. The header copies their URLs on their own, as +:group.', array( 'count' => count( $groups[ $group ] ), 'previous' => $previous, 'group' => $group ) )
											: __( 'There are no more to open after those of :previous.', array( 'previous' => $previous ) );
									@endphp
									<button type="button" class="btn btn-default btn-sm wporg-worklist-open-button wporg-worklist-open-next" data-group="{{ $group }}" data-conversations="{{ implode( ',', $groups[ $group ] ) }}" aria-label="{{ $next_label }}" title="{{ $next_title }}" @if ( ! $groups[ $group ] ) disabled @endif>+{{ $group }}</button>
								@endfor
							</div>
						@endforeach
						<a class="wporg-worklist-open-limit" href="{{ route( 'users.profile', array( 'id' => auth()->id() ) ) }}" title="{{ __( 'Change it in your profile' ) }}">{{ __( 'Up to :limit at a time', array( 'limit' => $limit ) ) }}</a>
					</div>
				@endif
			</div>
			<p class="wporg-worklist-description text-help">{{ $descriptions[ $section ] }}</p>

			@if ( $conversations )
				@if ( $selectable )
					@include('conversations/partials/bulk_actions', array( 'mailbox' => $mailbox ))
				@endif
				<table class="table wporg-worklist-table">
					<thead>
						<tr>
							@if ( $selectable )
								<th class="conv-cb wporg-worklist-cb"><input type="checkbox" class="toggle-all magic-checkbox" id="toggle-all"><label for="toggle-all"><span class="sr-only">{{ __( 'Select All Conversations' ) }}</span></label></th>
							@endif
							<th class="wporg-worklist-sender">{{ __( 'Sender' ) }}</th>
							<th class="wporg-worklist-subject">{{ __( 'Conversation' ) }}</th>
							<th class="wporg-worklist-threads">{{ __( 'Threads' ) }}</th>
							<th class="wporg-worklist-date">{{ __( 'Waiting Since' ) }}</th>
						</tr>
					</thead>
					<tbody>
						@foreach ( $conversations as $conversation )
							@php
								$url = $conversation->url();
							@endphp
							{{-- conv-row and conv-subject let the Tags module show tags added in bulk. --}}
							<tr class="@if ( $selectable ) conv-row @endif @if ( $conversation->isActive() ) is-active @endif" data-conversation_id="{{ $conversation->id }}">
								@if ( $selectable )
									<td class="conv-cb wporg-worklist-cb">
										<input type="checkbox" class="conv-checkbox magic-checkbox" id="cb-{{ $conversation->id }}" name="cb_{{ $conversation->id }}" value="{{ $conversation->id }}"><label for="cb-{{ $conversation->id }}"><span class="sr-only">{{ __( 'Select Conversation' ) }}: {{ $conversation->getSubject() }}</span></label>
									</td>
								@endif
								<td class="wporg-worklist-sender">
									<a href="{{ $url }}" title="{{ $conversation->customer_email }}">
										<span class="wporg-worklist-name">@if ( $conversation->customer ){{ $conversation->customer->getFullName( true ) }}@endif</span>
										<span class="wporg-worklist-email">{{ $conversation->customer_email }}</span>
									</a>
								</td>
								<td class="conv-subject wporg-worklist-subject">
									<a href="{{ $url }}">
										<p class="wporg-worklist-title">
											@if ( ! $conversation->isActive() )<span class="wporg-worklist-status">{{ $conversation->getStatusName() }}</span>@endif
											@action('conversations_table.before_subject', $conversation){{ $conversation->getSubject() }}@action('conversations_table.after_subject', $conversation)
										</p>
										<p class="wporg-worklist-preview">{{ $conversation->preview }}</p>
									</a>
								</td>
								<td class="wporg-worklist-threads">
									<a href="{{ $url }}"><span class="wporg-worklist-threads-count">{{ (int) $conversation->threads_count }}</span></a>
								</td>
								<td class="wporg-worklist-date">
									<a href="{{ $url }}" data-toggle="tooltip" data-html="true" data-placement="left" title="{{ $conversation->getDateTitle() }}">{{ $conversation->getWaitingSince( $folder ) }}</a>
								</td>
							</tr>
						@endforeach
					</tbody>
				</table>
			@else
				<p class="wporg-worklist-empty">{{ $list->empty_text() }}</p>
			@endif
		</section>
	@endforeach
</div>
@endsection
