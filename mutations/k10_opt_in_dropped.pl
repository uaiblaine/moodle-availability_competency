# Queue the cleanup with the setting off.
s/if \(!get_config\('availability_competency', 'cleanuponcompetencydeletion'\)\) \{/if (false) {/;
