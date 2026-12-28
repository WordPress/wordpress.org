<?php

spl_autoload_register(
	static function ( string $class_name ): void {
		static $class_map = array(
			'wporg\translationevents\attendee\attendee'                      => '/includes/attendee/attendee.php',
			'wporg\translationevents\attendee\attendee_adder'                => '/includes/attendee/attendee-adder.php',
			'wporg\translationevents\attendee\attendee_repository'           => '/includes/attendee/attendee-repository.php',
			'wporg\translationevents\event\event'                            => '/includes/event/event.php',
			'wporg\translationevents\event\event_capabilities'               => '/includes/event/event-capabilities.php',
			'wporg\translationevents\event\event_date'                       => '/includes/event/event-date.php',
			'wporg\translationevents\event\event_end_date'                   => '/includes/event/class-event-end-date.php',
			'wporg\translationevents\event\event_form_handler'               => '/includes/event/event-form-handler.php',
			'wporg\translationevents\event\event_repository'                 => '/includes/event/event-repository.php',
			'wporg\translationevents\event\event_start_date'                 => '/includes/event/class-event-start-date.php',
			'wporg\translationevents\event\events_query_result'              => '/includes/event/class-events-query-result.php',
			'wporg\translationevents\event\invalid_attendance_mode'          => '/includes/event/class-invalid-attendance-mode.php',
			'wporg\translationevents\event\invalid_end'                      => '/includes/event/class-invalid-end.php',
			'wporg\translationevents\event\invalid_start'                    => '/includes/event/class-invalid-start.php',
			'wporg\translationevents\event\invalid_status'                   => '/includes/event/class-invalid-status.php',
			'wporg\translationevents\event\invalid_time_zone'                => '/includes/event/class-invalid-time-zone.php',
			'wporg\translationevents\event_text_snippet'                     => '/includes/event-text-snippet.php',
			'wporg\translationevents\notifications\notifications_schedule'   => '/includes/notifications/notifications-schedule.php',
			'wporg\translationevents\notifications\notifications_send'       => '/includes/notifications/notifications-send.php',
			'wporg\translationevents\project\project_repository'             => '/includes/project/project-repository.php',
			'wporg\translationevents\routes\attendee\list_route'             => '/includes/routes/attendee/list.php',
			'wporg\translationevents\routes\attendee\remove_attendee_route'  => '/includes/routes/attendee/remove.php',
			'wporg\translationevents\routes\event\create_route'              => '/includes/routes/event/create.php',
			'wporg\translationevents\routes\event\delete_route'              => '/includes/routes/event/delete.php',
			'wporg\translationevents\routes\event\details_route'             => '/includes/routes/event/details.php',
			'wporg\translationevents\routes\event\edit_route'                => '/includes/routes/event/edit.php',
			'wporg\translationevents\routes\event\image_route'               => '/includes/routes/event/image.php',
			'wporg\translationevents\routes\event\list_route'                => '/includes/routes/event/list.php',
			'wporg\translationevents\routes\event\list_trashed_route'        => '/includes/routes/event/list-trashed.php',
			'wporg\translationevents\routes\event\rss_route'                 => '/includes/routes/event/rss.php',
			'wporg\translationevents\routes\event\translations_route'        => '/includes/routes/event/translations.php',
			'wporg\translationevents\routes\event\trash_route'               => '/includes/routes/event/trash.php',
			'wporg\translationevents\routes\route'                           => '/includes/routes/route.php',
			'wporg\translationevents\routes\user\attend_event_route'         => '/includes/routes/user/attend-event.php',
			'wporg\translationevents\routes\user\attendance_mode_route'      => '/includes/routes/user/attendance-mode.php',
			'wporg\translationevents\routes\user\host_event_route'           => '/includes/routes/user/host-event.php',
			'wporg\translationevents\routes\user\my_events_route'            => '/includes/routes/user/my-events.php',
			'wporg\translationevents\stats\event_stats'                      => '/includes/stats/class-event-stats.php',
			'wporg\translationevents\stats\stats_calculator'                 => '/includes/stats/stats-calculator.php',
			'wporg\translationevents\stats\stats_listener'                   => '/includes/stats/stats-listener.php',
			'wporg\translationevents\stats\stats_row'                        => '/includes/stats/class-stats-row.php',
			'wporg\translationevents\templates'                              => '/includes/templates.php',
			'wporg\translationevents\theme_loader'                           => '/includes/theme-loader.php',
			'wporg\translationevents\upgrade'                                => '/includes/upgrade.php',
			'wporg\translationevents\urls'                                   => '/includes/urls.php',
		);

		$key = strtolower( $class_name );
		if ( isset( $class_map[ $key ] ) ) {
			require_once __DIR__ . $class_map[ $key ];
		}
	}
);
