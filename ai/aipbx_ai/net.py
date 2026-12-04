"""Shared plumbing for the cloud calls' outbound HTTP: one opener, no redirects."""

import urllib.request


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """A redirect is refused, not followed: the address was validated before the request, and
    following it would send the credentials somewhere else. urllib turns the refused redirect
    into HTTPError, which every caller maps to its own error type with the status code."""

    def redirect_request(self, *args, **kwargs):
        return None


# One shared opener: no proxies from the environment (the address was checked first), no redirects.
OPENER = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect)
