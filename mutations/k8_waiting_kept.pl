# Leave the tasks whose work is done in the queue, to scan the site again.
s/if \(\$waiting\) \{/if (false) {/;
