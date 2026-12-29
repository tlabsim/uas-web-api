# Post translations

Deploy migration `0048_create_post_translations.php` before updating the entity
site. Set the same private `POST_TRANSLATION_TOKEN` in both server environments
(generate a fresh one with `php -r "echo bin2hex(random_bytes(32));"`).
Use HTTPS for the Web API URL outside local development. Never expose this
token to the dashboard or a browser. Refresh cached config on both servers.
Keep the existing translation driver configured on the entity site for misses.
Without the token, existing editions can be read but new automatic translations
only use the entity site's temporary cache.

## Read and generate

- `GET /api/post?id=42&include=translation` returns the published original plus
  `data.translation_source` (language and hash) and `data.translation` (object or
  null). Omit the include to get the original response. A read never runs a model.
- The entity reader prefers a published manual edition, then the saved translation.
  On a miss, it translates only when the opposite language is requested.
- `POST /api/posts/42/translations/bn` requires the server bearer token.
  Send JSON with `source_hash`, plain-text `title`, HTML `content`, and plain-text
  `excerpt` (null when absent). Use `en` for a Bengali original. A repeated write
  returns the existing edition, including any curator corrections.
- A change in title, content or excerpt changes the source hash. Older editions
  remain stored but cannot be selected for different content. On HTTP 409 reload
  the original. Withdrawn, scheduled and deleted posts are not public.

## Corrections

- `POST /api/posts/42/translations/bn/suggestions` accepts `translation_id` and
  a plain-text `suggestion` (5-2000 characters). The endpoint is limited to five
  requests per minute per IP. Suggestions never modify a public translation.
- Use the normal IMS bearer token and `X-IMS-Assignment` of the post owner's Web
  Curator for all editor routes. `GET /api/editor/posts/42/translations` returns
  `data.source`, `data.translations` and paginated `data.suggestions`. Display
  suggestions as escaped text, never as HTML.
- `PUT /api/editor/posts/42/translations/bn` takes the full translation fields
  above plus `revision` (0 to create, otherwise the current revision). A reviewed
  edition is immediately visible. Reload on HTTP 409 instead of overwriting.
- After incorporating or declining feedback, use
  `DELETE /api/editor/posts/42/translation-suggestions/{suggestionId}`.

Treat titles and excerpts as plain text. Bodies are sanitized on write and
should also be rendered through the site's normal rich-content sanitizer.
