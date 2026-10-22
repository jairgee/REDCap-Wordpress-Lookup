# NDC3 External Module

The NDC3 REDCap External Module provides the `@WP` action tag. It replaces a tagged text field with a searchable picklist whose choices are read from a WordPress REST API endpoint.

## Requirements

- REDCap with the External Modules framework (this module declares framework version 17).
- PHP 8 or later and the PHP cURL extension.
- A WordPress REST API endpoint reachable from the REDCap server without authentication. The endpoint must return JSON and expose the fields used by the action tag.

Check compatibility with your REDCap and PHP versions with your REDCap administrator before deploying the module.

## Installation

1. Install the module using your REDCap administrator's External Modules process.
2. Enable **NDC3** for the project.
3. In the module's project settings, set **WordPress base URL for entity lookups** to the WordPress site's base URL, for example `https://wordpress.example.org`. Do not include a trailing slash.
4. Add the `@WP` action tag to the annotation of a text field as described below.

The module defaults to `http://wordpress` if no base URL is configured. Configure the URL explicitly in deployed environments; use HTTPS where available.

## Configure a picklist

Add `@WP` with a JSON object to the tagged field's **Action Tags / Field Annotation** setting:

```text
@WP={"entity":"programs","value":"id","label":"title.rendered"}
```

The module requests:

```text
{WordPress base URL}/wp-json/wp/v2/{entity}?_fields={value},{label}&per_page=100
```

For the example above, the endpoint is `/wp-json/wp/v2/programs?_fields=id,title.rendered&per_page=100`.

| Property | Required | Meaning |
| --- | --- | --- |
| `entity` | Yes | WordPress REST API resource path after `/wp-json/wp/v2/`, such as `posts`, `categories`, or a custom post type's REST base. |
| `value` | Yes | Response property used as the saved identifier. Nested properties may use dot notation. |
| `label` | Yes | Response property displayed to the user. Nested properties may use dot notation. |
| `parameters` | No | Additional query-string text appended to the request URL. Start with `&`, for example `"parameters":"&status=publish"`. |

The resource must return an array of objects. The module resolves exact property paths first, then allows a property name to match the end of a nested path (for example, `program_id` can match `meta_box.program_id`). Labels are sorted alphabetically, without regard to case.

### Store the selected value

The tagged field must be a text field. The picklist displays the label and writes it to that field. It also writes the selected identifier to a separate text field named by adding `_id` to the tagged field's variable name.

For example, if the tagged field is `program`, add a companion field named `program_id` to the same instrument. The module does not create this field or change the project's data dictionary. Make sure the companion field is included wherever the tagged field is used, including survey instruments if applicable.

## Data handling and limits

- The module reads options with a server-side HTTP GET request; it does not create or update WordPress records.
- The endpoint request asks for at most 100 results. The module does not paginate through later pages.
- Responses are cached in the REDCap project's External Module settings for 15 minutes. A changed WordPress list may therefore take up to 15 minutes to appear.
- The option list is loaded when the data-entry form or survey containing the tagged field is displayed.
- The field's label and identifier are saved in REDCap as described above. The module does not validate that an identifier still exists in WordPress after it has been selected.
- The request does not send WordPress credentials. Do not expose sensitive records or fields through a REST endpoint that is accessible to the REDCap server without authentication.
- The module writes the requested URL and raw WordPress response to the PHP error log. Ensure those logs have appropriate access and retention controls, and avoid returning sensitive data from the endpoint.

## Troubleshooting

- **No options appear:** Confirm the project has enabled the module, the annotation is valid JSON, the `entity` is the REST API resource path, and the endpoint returns a JSON array from the REDCap server.
- **The label or identifier is missing:** Check that `label` and `value` name fields in the endpoint response and that the companion `{field_name}_id` text field is present on the instrument.
- **Changes are not visible yet:** The project-level response cache lasts 15 minutes.
- **The endpoint is not reachable:** Check the configured WordPress base URL, network access from the REDCap server, HTTPS certificate trust, and whether the endpoint allows unauthenticated requests.

## Development

- `ndc3.php` contains the module and picklist implementation.
- `classes/ActionTagHelper.php` parses REDCap field annotations and finds `@WP` tags.
- `config.json` defines the module metadata and project settings.

## License

This project is licensed under the MIT License. See [LICENSE](LICENSE) for details.
