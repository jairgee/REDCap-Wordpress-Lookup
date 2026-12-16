# Wordpress Lookup External Module

The Wordpress Lookup REDCap External Module provides the `@WP` action tag. It replaces a tagged text field with a searchable picklist whose choices are read from a WordPress REST API endpoint.

## Requirements

- REDCap with the External Modules framework (this module declares framework version 17).
- PHP 8 or later and the PHP cURL extension.
- A WordPress REST API endpoint reachable from the REDCap server without authentication. The endpoint must return JSON and expose the fields used by the action tag.

Check compatibility with your REDCap and PHP versions with your REDCap administrator before deploying the module.

## Installation

1. Install the module using your REDCap administrator's External Modules process.
2. Enable **Wordpress Lookup** for the project.
3. In the module's project settings, set **WordPress base URL for entity lookups** to the WordPress site's base URL, for example `https://wordpress.example.org`. Do not include a trailing slash.
4. Add the `@WP` action tag to the annotation of a text field as described below.

The module defaults to `http://wordpress` if no base URL is configured. Configure the URL explicitly in deployed environments; use HTTPS where available.

## Configure a picklist

Add `@WP` with a JSON object to the tagged field's **Action Tags / Field Annotation** setting. For a standard WordPress REST API resource, use `entity`:

```text
@WP={"entity":"programs","value":"id","label":"title.rendered"}
```

The module requests:

```text
{WordPress base URL}/wp-json/wp/v2/{entity}?_fields={value},{label}&per_page=100
```

For the example above, the endpoint is `/wp-json/wp/v2/programs?_fields=id,title.rendered&per_page=100`.

To use a custom WordPress REST route, specify its path with `endpoint` instead. The path is appended to the configured WordPress base URL and must stay on that site:

```text
@WP={"endpoint":"/wp-json/custom/v1/programs","value":"id","label":"name"}
```

The endpoint should return a JSON array of objects. Unlike the standard `entity` form, the custom endpoint form does not add `_fields` or `per_page` automatically; provide endpoint-specific query arguments with `parameters` or include them in the endpoint URL.

When a form has multiple `@WP` fields, changing one refreshes every other tagged field directly from its endpoint, bypassing the cache. Use REDCap piping syntax, `[field_name]`, in an endpoint or its `parameters` to pass current form values to a cascading endpoint. The value is URL-encoded before being sent:

```text
@WP={"endpoint":"/wp-json/custom/v1/locations","value":"id","label":"name","parameters":"&program_id=[program_id]"}
```

In this example, the endpoint receives the current REDCap value of the `program_id` field. The initial page load also refreshes fields with piped values using the form's current values. The legacy `{field_name}` placeholder remains supported; for a tagged field it uses the companion `{field_name}_id` value when present, rather than the label displayed in the tagged field.

| Property | Required | Meaning |
| --- | --- | --- |
| `entity` | Required unless `endpoint` is set | Resource path after `/wp-json/wp/v2/`, such as `posts`, `categories`, or a custom post type's REST base. |
| `endpoint` | Required unless `entity` is set | Path to a WordPress REST endpoint on the configured site, such as `/wp-json/custom/v1/programs`. Absolute URLs are not accepted. |
| `value` | Yes | Response property used as the saved identifier. Nested properties may use dot notation. |
| `label` | Yes | Response property displayed to the user. Nested properties may use dot notation. |
| `parameters` | No | Additional query-string text appended to the request URL, for example `"parameters":"&status=publish"`. `[field_name]` is replaced with that REDCap field's current value. The legacy `{field_name}` form uses the companion `{field_name}_id` value for tagged fields when present. |

The resource must return an array of objects. The module resolves exact property paths first, then allows a property name to match the end of a nested path (for example, `program_id` can match `meta_box.program_id`). Labels are sorted alphabetically, without regard to case.
If a lookup returns exactly one option, the module selects it automatically. A current selection is kept when it is still available.

### Store the selected value

The tagged field must be a text field. The picklist displays the label and writes it to that field. It also writes the selected identifier to a separate text field named by adding `_id` to the tagged field's variable name.

For example, if the tagged field is `program`, add a companion field named `program_id` to the same instrument. The module does not create this field or change the project's data dictionary. Make sure the companion field is included wherever the tagged field is used, including survey instruments if applicable.

## Data handling and limits

- The module reads options with a server-side HTTP GET request; it does not create or update WordPress records.
- The standard `entity` request asks for at most 100 results. The module does not paginate through later pages; custom endpoints control their own result limits.
- Initial static responses are cached in the REDCap project's External Module settings for 15 minutes. Refreshes after a tagged-field change, and initial loads for fields using placeholders, bypass the cache.
- The option list is loaded when the data-entry form or survey containing the tagged field is displayed.
- The field's label and identifier are saved in REDCap as described above. The module does not validate that an identifier still exists in WordPress after it has been selected.
- The request does not send WordPress credentials. Do not expose sensitive records or fields through a REST endpoint that is accessible to the REDCap server without authentication.
- HTTP, cURL, and invalid-JSON lookup failures are recorded in the PHP error log. The response body is not logged. Avoid returning sensitive data from an endpoint accessible to the REDCap server.

## Troubleshooting

- **No options appear:** Confirm the project has enabled the module, the annotation is valid JSON, `entity` or `endpoint` identifies a REST API resource, and the endpoint returns a JSON array of objects from the REDCap server.
- **The label or identifier is missing:** Check that `label` and `value` name fields in the endpoint response and that the companion `{field_name}_id` text field is present on the instrument.
- **Changes are not visible yet:** The project-level response cache lasts 15 minutes.
- **The endpoint is not reachable:** Check the configured WordPress base URL, network access from the REDCap server, HTTPS certificate trust, and whether the endpoint allows unauthenticated requests.

## Development

- `WordpressLookup.php` contains the module and picklist implementation.
- `classes/ActionTagHelper.php` parses REDCap field annotations and finds `@WP` tags.
- `config.json` defines the module metadata and project settings.

## License

This project is licensed under the MIT License. See [LICENSE](LICENSE) for details.
