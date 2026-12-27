# Go through the items in whatever order the database holds them: two cleanups at once could deadlock.
s/^                'id',$/                '',/m;
