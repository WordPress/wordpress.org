{{--
	In the header's menu: copies the download URLs of the plugins the agent has open, reviews' and cases' apart, as the plugin's status tells, a group
	at a time, those the worklists' +1 and +2 opened apart from the others; each shows once it has any, and downloads.js fills them.
--}}
@php
	$strings = array(
		'copied' => __( 'Copied' ),
		'add'    => __( 'Add to the URLs to copy' ),
		'remove' => __( 'Remove from the URLs to copy' ),
	);
	$first   = true;
@endphp
@foreach ( \Modules\WPOrgPluginReview\Services\Worklist::all() as $kind => $worklist )
	@php
		$copy_strings = $worklist->copy_strings();
	@endphp
	<li class="wporg-downloads wporg-downloads-kind hidden" data-kind="{{ $kind }}" title="{{ $copy_strings['title'] }}" @if ( $first ) data-strings="{{ json_encode( $strings ) }}" @endif>
		<span class="wporg-downloads-name"><i class="glyphicon glyphicon-{{ $worklist->icon }}" aria-hidden="true"></i> {{ $copy_strings['name'] }}</span>
		@for ( $group = 0; $group < \Modules\WPOrgPluginReview\Services\OpenOrder::GROUPS; $group++ )
			@php
				$text = $group ? __( ':count (+:group)', array( 'group' => $group ) ) : ':count';
				$one  = $group ? str_replace( ':group', (string) $group, $copy_strings['one_group'] ) : $copy_strings['one'];
				$many = $group ? str_replace( ':group', (string) $group, $copy_strings['many_group'] ) : $copy_strings['many'];
			@endphp
			<a href="#" class="wporg-downloads-copy hidden" role="button" data-group="{{ $group }}" data-text="{{ $text }}" data-one="{{ $one }}" data-many="{{ $many }}"></a>
		@endfor
	</li>
	@php
		$first = false;
	@endphp
@endforeach
<li class="wporg-downloads hidden">
	<a href="#" class="wporg-downloads-clear" role="button" title="{{ __( 'Remove all the URLs' ) }}" aria-label="{{ __( 'Remove all the URLs' ) }}"><i class="glyphicon glyphicon-trash"></i></a>
</li>
