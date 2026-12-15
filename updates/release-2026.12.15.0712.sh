#!/bin/bash

# PCD570: Events Manager 7.10.1 adds wp_em_event_recurrences.recurrence_bymonthday.
# EM only runs its installer on init for a manage_options user, and customers are
# never administrators, so recurring-event saves would fail until a staff admin
# visited. Run the installer here instead.
wp eval 'if ( function_exists( "em_upgrade_plugin_check" ) ) { em_upgrade_plugin_check(); echo "dbem_version=" . get_option( "dbem_version" ) . PHP_EOL; }'
