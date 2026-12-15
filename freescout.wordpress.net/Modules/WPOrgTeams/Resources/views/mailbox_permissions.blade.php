@extends('layouts.app')

@section('title_full', __('Mailbox Permissions') . ' - ' . $mailbox->name)

@section('sidebar')
	@include('partials/sidebar_menu_toggle')
	@include('mailboxes/sidebar_menu')
@endsection

@section('content')
	<div class="section-heading">
		{{ __('Permissions') }}
	</div>

	@include('partials/flash_messages')

	<div class="container form-container">
		<div class="row">
			<form method="POST" action="{{ route( 'mailboxes.permissions.save', array( 'id' => $mailbox->id ) ) }}">
				{{ csrf_field() }}

				<div class="col-xs-12">
					<h3>{{ __('Teams') }}</h3>
					<p class="block-help">{{ __('Members of these teams have access to this mailbox, with each setting checked for any of their teams. Give a team this mailbox on its page under Manage » Teams.') }}</p>
				</div>

				<div class="col-xs-12" style="overflow-x: auto;">
					@if ( count( $teams ) )
						<table class="table">
							<tr class="table-header-nb">
								<th>{{ __('Team') }}</th>
								@foreach ( \App\Mailbox::$access_permissions as $perm )
									<th class="text-center" style="width: 1%; white-space: nowrap;">{{ \App\Mailbox::getAccessPermissionName( $perm ) }}</th>
								@endforeach
							</tr>
							@foreach ( $teams as $team )
								<tr>
									<td>
										<strong><i class="glyphicon glyphicon-{{ $team['icon'] }}" aria-hidden="true"></i> {{ $team['name'] }}</strong>
										@if ( count( $team['members'] ) )
											<details class="text-help">
												<summary style="display: list-item; cursor: pointer;">{{ trans_choice( ':count member|:count members', count( $team['members'] ), array( 'count' => count( $team['members'] ) ) ) }}</summary>
												{{ implode( ', ', $team['members'] ) }}
											</details>
										@else
											<div class="text-help">{{ __('No members') }}</div>
										@endif
									</td>
									@foreach ( \App\Mailbox::$access_permissions as $perm )
										<td class="text-center">
											<input type="checkbox" name="managers[{{ $team['id'] }}][access][{{ $perm }}]" value="{{ $perm }}" aria-label="{{ $team['name'] }}: {{ \App\Mailbox::getAccessPermissionName( $perm ) }}" @if ( in_array( $perm, $team['access'], true ) ) checked="checked" @endif @if ( ! $team['editable'] ) disabled="disabled" @endif>
										</td>
									@endforeach
								</tr>
							@endforeach
						</table>

						@if ( collect( $teams )->contains( 'editable', false ) )
							<p class="text-help">{{ __('You can’t change the settings of the teams you’re in.') }}</p>
						@endif
					@else
						<p class="text-help">{{ __('No team has this mailbox yet.') }}</p>
					@endif

					@if ( count( $outside ) )
						<p class="text-help">{{ __('Also with access, outside any team: :users', array( 'users' => implode( ', ', $outside ) )) }}</p>
					@endif
				</div>

				<div class="col-xs-12 margin-top">
					<h3>{{ __('Administrators') }}</h3>
					<p class="block-help">{{ __('Administrators have access to every mailbox. Those checked here aren’t offered in this mailbox’s Assign list.') }}</p>

					@foreach ( $admins as $admin )
						<div class="control-group">
							<label class="checkbox" for="wporgteams-hide-{{ $admin['id'] }}">
								<input type="checkbox" name="managers[{{ $admin['id'] }}][hide]" id="wporgteams-hide-{{ $admin['id'] }}" value="1" @if ( $admin['hidden'] ) checked="checked" @endif> {{ $admin['name'] }}
							</label>
						</div>
					@endforeach
				</div>

				<div class="col-xs-12">
					<div class="form-group margin-top">
						<button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
					</div>
				</div>
			</form>
		</div>
	</div>
@endsection
