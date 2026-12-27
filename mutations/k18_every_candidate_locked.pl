# Lock every item with a restriction by competency, those that need no change included.
s/if \(self::remove_competencies_from_json\(\$record->availability, \$competencyids\) === \$record->availability\) \{/if (false) {/;
