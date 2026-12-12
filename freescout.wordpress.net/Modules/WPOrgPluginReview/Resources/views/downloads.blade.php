{{--
	In the header's menu: copies the download URLs of the plugins in review the agent has open, a group at a time, those the worklists' +1 and +2 opened
	apart from the others; each shows once it has any, and downloads.js fills them.
--}}
@php
	$strings = array(
		'one'        => __( 'Copy 1 URL' ),
		'many'       => __( 'Copy :count URLs' ),
		'one_group'  => __( 'Copy 1 URL (+:group)' ),
		'many_group' => __( 'Copy :count URLs (+:group)' ),
		'copied'     => __( 'Copied' ),
		'add'        => __( 'Add to the URLs to copy' ),
		'remove'     => __( 'Remove from the URLs to copy' ),
	);
@endphp
@for ( $group = 0; $group < \Modules\WPOrgPluginReview\Services\OpenOrder::GROUPS; $group++ )
	@php
		$copy_title = $group
			? __( 'Copy the download URLs of the plugins in review you opened with a +:group button, in the order you opened them', array( 'group' => $group ) )
			: __( 'Copy the download URLs of the plugins in review you have open, other than those a +1 or +2 button opened, in the order you opened them' );
	@endphp
	<li class="wporg-downloads hidden" data-group="{{ $group }}" @if ( ! $group ) data-strings="{{ json_encode( $strings ) }}" @endif>
		<a href="#" class="wporg-downloads-copy" role="button" title="{{ $copy_title }}"><i class="glyphicon glyphicon-download-alt"></i> <span class="wporg-downloads-label"></span></a>
	</li>
@endfor
<li class="wporg-downloads hidden">
	<a href="#" class="wporg-downloads-clear" role="button" title="{{ __( 'Remove all the URLs' ) }}" aria-label="{{ __( 'Remove all the URLs' ) }}"><i class="glyphicon glyphicon-trash"></i></a>
</li>
