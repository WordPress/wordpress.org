{{-- On Manage » System » Status, after Info: whether something big, like an import's attachments, fits. --}}
<h3 id="wporgsite-disk-space">{{ __( 'Disk Space' ) }}</h3>
<table class="table table-dark-header table-bordered table-responsive">
	<tbody>
		@if ( $space )
			<tr>
				<th>{{ __( 'Free' ) }}</th>
				<td class="table-main-col">{{ \Helper::humanFileSize( $space['free'], 'GB' ) }} ({{ round( $space['free'] / $space['total'] * 100 ) }}%)</td>
			</tr>
			<tr>
				<th>{{ __( 'Used' ) }}</th>
				<td class="table-main-col">{{ \Helper::humanFileSize( $space['used'], 'GB' ) }} ({{ round( $space['used'] / $space['total'] * 100 ) }}%)</td>
			</tr>
			<tr>
				<th>{{ __( 'Total' ) }}</th>
				<td class="table-main-col">{{ \Helper::humanFileSize( $space['total'], 'GB' ) }}</td>
			</tr>
		@else
			<tr>
				<th>{{ __( 'Free' ) }}</th>
				<td class="table-main-col">{{ __( 'Couldn’t be read' ) }}</td>
			</tr>
		@endif
	</tbody>
</table>
<p class="text-help">{{ __( 'Of the disk that holds :path, where attachments are stored.', array( 'path' => $path ) ) }}</p>
