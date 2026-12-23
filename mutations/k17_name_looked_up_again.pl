# Look the competency's name up to evaluate a restriction, one query for each competency of a course page.
s/if \(\$userid <= 0\) \{/if (\$userid <= 0 || \$this->get_competency_name() === false) {/;
