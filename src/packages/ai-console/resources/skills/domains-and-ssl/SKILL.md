---
name: domains-and-ssl
description: Add a domain to a project, explain the DNS records it needs and request its Let's Encrypt certificate. Use for any domain, DNS or SSL certificate request.
---

# Domains and SSL

The Engine tools carry the `mcp_tools_` prefix in this console. Every Engine tool takes the project as `name`.

1. **Look first.** `domain_list` for the project: never add a domain that is already there. The `main` domain is
   the project's address; `addon` and `sub` domains sit beside it.
2. **Add it.** `domain_create` with the project name, the `domain` and its `type`: `addon` for a name of its own,
   `sub` for a subdomain with `parent_domain` (one of the project's domains). Send `sub`, not `subdomain`.
   `www.example.com` is created as `example.com` with `www.` as an alias.
3. **DNS.** Tell the user the records to set at their DNS provider: an `A` record (and `AAAA` where there is one)
   for the name and its `www.` at the server's address, as the answer or `domain_list` gives it. DNS takes
   minutes to hours to spread.
4. **Certificate.** Let's Encrypt needs the domain to point at the server and port 80 open to everyone. When the
   DNS is in place, call `ssl_cert_request` with `dry_run: true` first (`ineligible_reason: null` means it may be
   issued), then without it. If it fails, quote the error: usually the DNS does not point here yet. Let's Encrypt
   allows 5 failed tries per name an hour: never retry in a loop; ask the user to wait and try again.
5. **Read it back.** `ssl_cert_get` for the domain (`status: trusted`, `days_remaining`) and `domain_list`, and
   report them. Once the certificate is trusted, offer `domain_update` with `force_https_redirect: true`.

Never delete the `main` domain: the site loses its address. Ask before removing any domain.
