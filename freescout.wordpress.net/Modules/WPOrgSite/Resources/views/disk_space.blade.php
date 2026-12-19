{{-- On Manage » System » Status, after Info: whether something big, like an import's attachments, fits. --}}
<h3 id="wporgsite-disk-space">{{ __( 'Disk Space' ) }}</h3>
<table class="table table-dark-header table-bordered table-responsive">
	<tbody>
		<tr>
			<th>{{ __( 'Attachments (:path)', array( 'path' => $path ) ) }}</th>
			<td class="table-main-col">
				@if ( $space )
					{{ __( ':free free, :used used (:percent%), of :total', array( 'free' => \Helper::humanFileSize( $space['free'], 'GB' ), 'used' => \Helper::humanFileSize( $space['used'], 'GB' ), 'percent' => round( $space['used'] / $space['total'] * 100 ), 'total' => \Helper::humanFileSize( $space['total'], 'GB' ) ) ) }}
				@else
					{{ __( 'Couldn’t be read' ) }}
				@endif
			</td>
		</tr>
	</tbody>
</table>
