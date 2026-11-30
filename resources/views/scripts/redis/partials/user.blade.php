{{--
    Creates the site's Redis user, or gives it a new password. "reset" clears whatever it had,
    so the rules below are all it can do: only keys and channels under its prefix, nothing
    that reads or changes the whole server, and FLUSHDB, which empties only the database it
    selected. Its two databases are given to no other site, so clearing its cache clears nothing else.
    Usernames, prefixes and passwords are letters, numbers and ":" only.
--}}
panel_redis >/dev/null <<'PANEL_REDIS'
ACL SETUSER {!! $redis['username']->value !!} reset on >{!! $redis['password']->value !!} ~{!! $redis['prefix']->value !!}* &{!! $redis['prefix']->value !!}* +@all -@dangerous +flushdb +info
ACL SAVE
PANEL_REDIS
echo "Redis user {!! $redis['username']->value !!} can use keys starting with {!! $redis['prefix']->value !!} in databases {!! $redis['database']->value !!} and {!! $redis['cacheDatabase']->value !!}."
