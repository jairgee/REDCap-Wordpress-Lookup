<?php
/**
 * WordPress Lookup REDCap External Module.
 *
 * Replaces text fields annotated with @WP by searchable Select2 picklists.
 * Option values are loaded from a WordPress REST endpoint and stored in companion
 * <field_name>_id fields.
 */

namespace Jairgee\WordpressLookup;

use Form;
use REDCap;

include_once(__DIR__ . "/classes/ActionTagHelper.php");

/**
 * Implements the WordPress Lookup external module hooks and REST lookups.
 */
class WordpressLookup extends \ExternalModules\AbstractExternalModule
{
    /** @var bool Whether the current hook is running on a survey page. */
    protected $isSurvey=false;
    /** @var array Raw @WP action-tag fields and parameters. */
    protected $taggedFields=array();
    /** @var array|null Parameters for fields serialized to the browser. */
    protected $jsonFields=array();
    protected $Proj;
    protected $lang;
    protected $user_rights;
    protected $event_id;
    protected $record;
    protected $instrument;
    protected $repeat_instance;

    private $Tags = array('@WP');

    /**
     * Initializes module state when a data-entry form is rendered.
     */
    function redcap_data_entry_form($project_id, $record, $instrument, $event_id, $group_id, $repeat_instance) {
        $this->initHook($record, $instrument, $event_id, $repeat_instance);
        $this->pageTop();
    }

    /**
     * Initializes module state when a survey page is rendered.
     */
    function redcap_survey_page_top($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {
        $this->initHook($record, $instrument, $event_id, $repeat_instance, true);
        $this->pageTop();
    }

    /**
     * Stores REDCap context globals for use by the module hooks.
     */
    protected function initHook($record, $instrument, $event_id, $repeat_instance, $isSurvey=false) {
        global $Proj, $lang, $user_rights;
        $this->Proj = $Proj;
        $this->lang = &$lang;
        $this->user_rights = &$user_rights;
        $this->record = $record;
        $this->instrument = $instrument;
        $this->event_id = $event_id;
        $this->repeat_instance = $repeat_instance;
        $this->isSurvey = $isSurvey;
    }

    /**
     * Finds tagged fields and inserts the browser implementation.
     */
    protected function pageTop() {
        $this->getTaggedFields();
        $this->insertJS();
    }

    /**
     * Parses @WP annotations and loads static picklist options.
     */
    protected function getTaggedFields() {
        $this->taggedFields = ActionTagHelper::getActionTags($this->Tags);
        foreach ($this->taggedFields as $tag => $tagData) {
            foreach ($tagData as $field => $param_array) {
                if ($tag=="@WP") {
                    $this->taggedFields[$tag][$field] = json_decode($param_array[0],true);
                    $params = $this->taggedFields[$tag][$field];
                    $options = $this->hasValuePlaceholders($params)
                        ? []
                        : $this->getPicklistOptions($params);
                    $this->taggedFields[$tag][$field]['options'] = $options;
                    $this->jsonFields = $this->taggedFields[$tag];
                }
            }
        }
    }

    /**
     * Handles refresh requests from Select2 controls.
     *
     * @param string $action AJAX action name.
     * @param array $payload Field name and current REDCap form values.
     * @return array Select2-compatible option objects.
     */
    public function redcap_module_ajax($action, $payload, $project_id, $record, $instrument, $event_id, $repeat_instance, $survey_hash, $response_id, $survey_queue_hash, $page, $page_full, $user_id, $group_id) {
        if ($action !== 'get-options' || !isset($payload['field']) || !is_string($payload['field'])) {
            return [];
        }

        $taggedFields = ActionTagHelper::getActionTags($this->Tags, null, $instrument);
        $tagParams = $taggedFields['@WP'][$payload['field']][0] ?? null;
        $params = is_string($tagParams) ? json_decode($tagParams, true) : null;

        if (!is_array($params)) {
            return [];
        }

        $values = [];
        if (isset($payload['values']) && is_array($payload['values'])) {
            foreach ($payload['values'] as $name => $value) {
                if (
                    is_string($name) &&
                    (is_string($value) || is_numeric($value) || is_bool($value))
                ) {
                    $values[$name] = (string) $value;
                }
            }
        }

        foreach ($taggedFields['@WP'] ?? [] as $taggedField => $unused) {
            $idField = $taggedField . '_id';
            if (!array_key_exists($idField, $values)) {
                $values[$idField] = '';
            }
        }

        return $this->getPicklistOptions($params, true, $values);
    }

    /**
     * Converts WordPress records into sorted Select2 options.
     *
     * @param array $params Parsed @WP parameters.
     * @param bool $ignoreCache Whether to bypass the project-level response cache.
     * @param array $values Current REDCap field values for placeholders.
     * @return array{id:string|int,text:string|int}[] Select2-compatible options.
     */
    protected function getPicklistOptions(array $params, bool $ignoreCache = false, array $values = []): array {
        $options = [];
        foreach ($this->getWPOptions($params, $ignoreCache, $values) as $row) {
            $flatRow = $this->flattenArray($row);
            $value = $this->resolveField($flatRow, $params['value'] ?? '');
            $label = $this->resolveField($flatRow, $params['label'] ?? '');

            if ($value !== null && $label !== null) {
                $options[] = [
                    'id' => $value,
                    'text' => $label,
                ];
            }
        }

        usort($options, function ($a, $b) {
            return strnatcasecmp($a['text'], $b['text']);
        });

        return $options;
    }

    /**
     * Checks whether an endpoint or parameters contain a supported placeholder.
     */
    private function hasValuePlaceholders(array $params): bool {
        foreach (['endpoint', 'parameters'] as $key) {
            if (
                isset($params[$key]) &&
                is_string($params[$key]) &&
                preg_match('/\{[a-zA-Z0-9_-]+\}|\[[a-zA-Z0-9_-]+\]/', $params[$key])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recursively flattens nested response objects using dot notation.
     *
     * @param array $array Response object or nested array.
     * @param string $prefix Dot-separated path accumulated during recursion.
     * @return array Flattened key/value pairs.
     */
    private function flattenArray($array, $prefix = '') {
        $result = [];

        foreach ($array as $key => $value) {
            $newKey = $prefix ? $prefix . '.' . $key : $key;

            if (is_array($value)) {
                $result = array_merge($result, $this->flattenArray($value, $newKey));
            } else {
                $result[$newKey] = $value;
            }
        }

        return $result;
    }

    /**
     * Resolves an exact or suffix-matching field name in a flattened response.
     *
     * @param array $flatRow Flattened WordPress response row.
     * @param string $fieldName Configured value or label field.
     * @return mixed|null Resolved scalar value, or null when not found.
     */
    private function resolveField($flatRow, $fieldName) {
        // Exact match first
        if (isset($flatRow[$fieldName])) {
            return $flatRow[$fieldName];
        }

        // Try suffix match (e.g. "*.program_id")
        foreach ($flatRow as $key => $value) {
            if (str_ends_with($key, '.' . $fieldName)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Serializes tagged fields and initializes Select2 controls in the browser.
     */
    protected function insertJS() {
        
        if (defined('PAGE') && PAGE === 'ExternalModules/manager/ajax/list-hooks.php') {
            return;
        }

        $this->initializeJavascriptModuleObject();
        $jsmoName = $this->getJavascriptModuleObjectName();

        ?>

        <script type='text/javascript'>
            $(document).ready(function() {
                // State and configuration passed from REDCap to the browser.
                var taggedFields = <?php print json_encode($this->jsonFields); ?>;
                var module = <?=$jsmoName?>;
                var fieldNames = Object.keys(taggedFields);
                // Prevent stale AJAX responses from overwriting a newer lookup.
                var requestVersions = {};

                fieldNames.forEach(fieldName => {
                    createSelectBox(fieldName, taggedFields[fieldName]['options'], refreshOtherFields);
                });

                fieldNames.forEach(fieldName => {
                    if (!hasValuePlaceholders(taggedFields[fieldName])) {
                        updateOptions(fieldName, taggedFields[fieldName]['options'], false);
                    }
                });

                fieldNames.forEach(fieldName => {
                    if (hasValuePlaceholders(taggedFields[fieldName])) {
                        refreshField(fieldName, getFormValues());
                    }
                });

                function hasValuePlaceholders(params) {
                    return ['endpoint', 'parameters'].some(function(key) {
                        return typeof params[key] === 'string' &&
                            /\{[a-zA-Z0-9_-]+\}|\[[a-zA-Z0-9_-]+\]/.test(params[key]);
                    });
                }

                function getFormValues() {
                    var values = {};
                    $('input[name], select[name], textarea[name]').each(function() {
                        if (!this.name || this.disabled) return;
                        if ((this.type === 'checkbox' || this.type === 'radio') && !this.checked) return;

                        var value = $(this).val();
                        if (Array.isArray(value)) value = value.join(',');
                        if (value !== undefined && value !== null) {
                            values[this.name] = String(value);
                        }
                    });

                    fieldNames.forEach(function(fieldName) {
                        var $idInput = $('input[name="' + fieldName + '_id"]');
                        var $select = $('input[name="' + fieldName + '"]').next('select');
                        var idValue = $idInput.val();
                        if (idValue === undefined || idValue === null || idValue === '') {
                            idValue = $select.val();
                        }
                        values[fieldName + '_id'] = String(idValue || '');
                    });

                    return values;
                }

                function refreshOtherFields(changedField) {
                    var values = getFormValues();
                    fieldNames.forEach(function(fieldName) {
                        if (fieldName !== changedField) {
                            refreshField(fieldName, values);
                        }
                    });
                }

                function refreshField(fieldName, values) {
                    var requestVersion = (requestVersions[fieldName] || 0) + 1;
                    requestVersions[fieldName] = requestVersion;
                    setFieldLoading(fieldName);

                    module.ajax('get-options', {
                        field: fieldName,
                        values: values
                    }).then(function(options) {
                        if (requestVersions[fieldName] !== requestVersion) {
                            return;
                        }
                        if (!Array.isArray(options)) {
                            throw new Error('Invalid options response');
                        }
                        updateOptions(fieldName, options);
                    }).catch(function(error) {
                        console.error('Unable to refresh WordPress options for ' + fieldName, error);
                        if (requestVersions[fieldName] === requestVersion) {
                            restoreFieldAfterLoadFailure(fieldName);
                        }
                    });
                }

                function setFieldLoading(fieldName) {
                    var $select = $('input[name="' + fieldName + '"]').next('select');
                    var loadingOption = new Option('Loading...', '__wordpress_lookup_loading__');
                    loadingOption.setAttribute('data-wordpress-lookup-loading', 'true');

                    $select.prop('disabled', true);
                    $select.append(loadingOption)
                        .val('__wordpress_lookup_loading__')
                        .trigger('change.select2');
                }

                function restoreFieldAfterLoadFailure(fieldName) {
                    var $select = $('input[name="' + fieldName + '"]').next('select');
                    var currentValue = String($('input[name="' + fieldName + '_id"]').val() || '');

                    $select.find('option[data-wordpress-lookup-loading="true"]').remove();
                    $select.val(currentValue).trigger('change.select2');
                    $select.prop('disabled', false);
                }

                function updateOptions(fieldName, options, refreshDependents = true) {
                    var $select = $('input[name="' + fieldName + '"]').next('select');
                    var $input = $('input[name="' + fieldName + '"]');
                    var $inputId = $('input[name="' + fieldName + '_id"]');
                    var currentValue = String($inputId.val() || '');
                    var selectedOption = options.find(function(option) {
                        return String(option.id) === currentValue;
                    });
                    if (!selectedOption && options.length === 1) {
                        selectedOption = options[0];
                    }

                    $select.empty().append(new Option('', ''));
                    options.forEach(function(option) {
                        $select.append(new Option(String(option.text), String(option.id)));
                    });

                    var selectionChanged = false;
                    if (selectedOption) {
                        $select.val(String(selectedOption.id));
                        $input.val(selectedOption.text);
                        $inputId.val(selectedOption.id);
                        selectionChanged = String(selectedOption.id) !== currentValue;
                    } else {
                        $select.val('');
                        if (currentValue !== '') {
                            $input.val('');
                            $inputId.val('');
                            selectionChanged = true;
                        }
                    }

                    $select.trigger('change.select2');
                    $select.prop('disabled', false);

                    if (selectionChanged) {
                        $input.trigger('change');
                        $inputId.trigger('change');
                        if (refreshDependents) {
                            refreshOtherFields(fieldName);
                        }
                    }
                }
            });

        // Rebuild one Select2 control and synchronize it with its REDCap fields.
        function createSelectBox(fieldname, options, onChange) {
            const inputBox = $('input[name=' + fieldname + ']');
            inputBox.hide();

            const inputBoxId = $('input[name=' + fieldname + '_id]');

            // Create empty select
            const selectBox = document.createElement('select');
            selectBox.style.width = '100%';

            // add empty option (required for placeholder)
            const emptyOption = document.createElement('option');
            emptyOption.value = '';
            selectBox.appendChild(emptyOption);

            // Insert into DOM
            inputBox.after(selectBox);
            const $select = $(selectBox);

            // Initialize Select2 with DIRECT DATA
            $select.select2({
                data: options,
                placeholder: '-- Choose --',
                allowClear: true,
                width: 'resolve'
            });

            // Restore existing value
            if (inputBoxId.val()) {
                $select.val(inputBoxId.val()).trigger('change');
            }

            // Sync back to REDCap fields
            $select.on('change', function () {
                const selected = $select.select2('data')[0];

                if (selected) {
                    inputBox.val(selected.text);
                    inputBoxId.val(selected.id);
                } else {
                    inputBox.val('');
                    inputBoxId.val('');
                }

                inputBox.trigger('change');
                inputBoxId.trigger('change');
                onChange(fieldname);
            });
        }

        </script>
        <?php
    }

    /**
     * Retrieves records from WordPress and validates the HTTP/JSON response.
     *
     * Results may be reused from a project setting cache for 15 minutes.
     * Placeholder-based lookups and explicit refreshes bypass the cache.
     *
     * @param array $params Parsed @WP parameters.
     * @param bool $ignoreCache Whether to bypass cached results.
     * @param array $values Current REDCap field values.
     * @return array WordPress response records.
     */
    protected function getWPOptions(array $params, bool $ignoreCache = false, array $values = []): array {

        $cacheKey = 'wp_cache_' . md5(json_encode($params));

        $cached = $ignoreCache ? null : $this->getProjectSetting($cacheKey);

        if (!empty($cached)) {
            $cached = json_decode($cached, true);

            // 15 minute TTL
            if (
                isset($cached['cached_at']) &&
                (time() - $cached['cached_at']) < (15 * 60) &&
                isset($cached['data']) &&
                is_array($cached['data'])
            ) {
                return $cached['data'];
            }
        }
    
        $base_url = $this->getProjectSetting('wordpress-url') ?: 'http://wordpress';
        $base_url = rtrim($base_url, '/');

        if (isset($params['endpoint'])) {
            if (!is_string($params['endpoint'])) {
                error_log('Wordpress Lookup error: endpoint must be a path on the configured WordPress site.');
                return [];
            }

            $endpoint = trim($params['endpoint']);
            $endpoint_parts = parse_url($endpoint);

            if (
                $endpoint === '' ||
                $endpoint_parts === false ||
                isset($endpoint_parts['scheme']) ||
                isset($endpoint_parts['host']) ||
                str_starts_with($endpoint, '//')
            ) {
                error_log('Wordpress Lookup error: endpoint must be a path on the configured WordPress site.');
                return [];
            }

            $wp_url = $base_url . '/' . ltrim($endpoint, '/');
        } elseif (isset($params['entity'], $params['value'], $params['label'])) {
            $wp_url = $base_url . '/wp-json/wp/v2/' . $params['entity']
                . '?_fields=' . $params['value'] . ',' . $params['label']
                . '&per_page=100';
        } else {
            error_log('Wordpress Lookup error: specify endpoint, or entity, value, and label.');
            return [];
        }

        if (isset($params['parameters']) && $params['parameters'] !== '') {
            $query_parameters = ltrim((string) $params['parameters'], '?&');
            if ($query_parameters !== '') {
                $wp_url .= (str_contains($wp_url, '?') ? '&' : '?') . $query_parameters;
            }
        }

        $wp_url = preg_replace_callback(
            '/\{([a-zA-Z0-9_-]+)\}|\[([a-zA-Z0-9_-]+)\]/',
            function ($matches) use ($values) {
                $isIdPlaceholder = $matches[1] !== '';
                $fieldName = $isIdPlaceholder ? $matches[1] : $matches[2];

                if ($isIdPlaceholder) {
                    $valueName = $fieldName . '_id';
                    if (!array_key_exists($valueName, $values)) {
                        $valueName = $fieldName;
                    }

                    return rawurlencode($values[$valueName] ?? '');
                }

                if (!array_key_exists($fieldName, $values)) {
                    return $matches[0];
                }

                return rawurlencode($values[$fieldName]);
            },
            $wp_url
        );

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $wp_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log('Wordpress Lookup cURL error: ' . $curl_error);
            return [];
        }

        if ($http_code < 200 || $http_code >= 300) {
            error_log('Wordpress Lookup returned HTTP status ' . $http_code . '.');
            return [];
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            error_log('Wordpress Lookup returned invalid JSON: ' . json_last_error_msg());
            return [];
        }

        foreach ($data as $row) {
            if (!is_array($row)) {
                error_log('Wordpress Lookup must return a JSON array of objects.');
                return [];
            }
        }

        // Save to cache
        if (!$ignoreCache) {
            $this->setProjectSetting(
                $cacheKey,
                json_encode([
                    'cached_at' => time(),
                    'data' => $data
                ])
            );
        }

        return $data;
    }

}
