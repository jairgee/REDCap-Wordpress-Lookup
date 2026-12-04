<?php

namespace Jairgee\WordpressLookup;

use \REDCap as REDCap;

/**
 * Parses REDCap custom action tags and their JSON or text parameters.
 *
 * Based on Andy Martin's ActionTagHelper and extended to support multiple
 * instances of the same action tag on a field.
 */
class ActionTagHelper
{
    /** @var array<int|string,mixed[]> Cache of parsed action-tag searches. */
    static $cache = array();

    /**
     * Returns matching action tags and parameters from REDCap field metadata.
     *
     * @param string|string[]|null $tags Action-tag names to include.
     * @param string|string[]|null $fields Field names to include.
     * @param string|string[]|null $instruments Instrument names to include.
     * @throws \Exception When REDCap metadata retrieval fails.
     * @return array<string,array<string,string[]>> Matching tags grouped by tag and field.
     */
    static function getActionTags($tags = NULL, $fields = NULL, $instruments = NULL) {

        // Check to see if this search has been cached
        $arg_key = md5(json_encode(func_get_args()));
        if (isset(self::$cache[$arg_key])) {
            return self::$cache[$arg_key];
        }

        // Convert tag_filter into uppercase array
        if (!empty($tags)) {
            if (!is_array($tags)) $tags = array($tags);
            $tags = array_map('strtoupper', $tags);
        }

        // Get the metadata with applied filters
        $q = REDCap::getDataDictionary('json', false, $fields, $instruments);
        $metadata = json_decode($q, true);

        // Build action_tag array
        $action_tags = array();
        foreach ($metadata as $field) {
            $field_name = $field['field_name'];
            $field_annotation = $field['field_annotation'];
            $parsed_tags = self::parseActionTags($field_annotation);
            
            foreach ($parsed_tags as $tag) {
                // All action-tags should be parsed as uppercase
                $action_tag = strtoupper($tag['actiontag']);

                // If we are filtering, skip non-specified tags
                if ($tags AND !in_array($action_tag, $tags)) continue;
                
                // Initialize the action_tag node
                if (!isset($action_tags[$action_tag])) $action_tags[$action_tag] = array();

                $action_tags[$action_tag][$field_name][] = isset($tag['params']) ? $tag['params'] : "";
            }
        }
        // Cache this search
        self::$cache[$arg_key] = $action_tags;
        return $action_tags;
    }


    /**
     * Parses a string for arrays of actiontags (optionally filtering by the supplied tag)
     * Examples of valid action tags are:
     * @TAG1
     * @TAG2=1,2,3
     * @TAG3={
     *   "key":"value",
     *   "key2","value2"
     * }
     *
     * The results are an array where each match is an actiontag with a key of
     * [0] => [
     *   "actiontag" => "@TAG1"
     * ],
     * [1] => [
     *   "actiontag" => "@TAG2",
     *   "params"    => "1,2,3"
     * ],
     * [2] => [
     *   "actiontag" => "@TAG3",
     *   "params"    => "{"key":"value","key2","value2"}
     *
     * https://regex101.com/r/fL2rM8/5
     *
     * @param string $string Field annotation text, for example @FOO=BAR or @FOO={"param":"bar"}.
     * @param string|null $tag_only Optional action tag to isolate.
     * @return array|false Parsed action-tag records, or false when none are found.
     */
    static function parseActionTags($string, $tag_only = null) {
        $re = "/(?(DEFINE)
          (?<number>    -?  (?= [1-9]|0(?!\d) ) \d+ (\.\d+)? ([eE] [+-]? \d+)? )
          (?<boolean>   true | false | null )
          (?<string>    \" ([^\"\\\\]* | \\\\ [\"\\\\bfnrt\/] | \\\\ u [0-9a-f]{4} )* \" )
          (?<array>     \[  (?:  (?&json)  (?: , (?&json)  )*  )?  \s* \] )
          (?<pair>      \s* (?&string) \s* : (?&json)  )
          (?<object>    \{  (?:  (?&pair)  (?: , (?&pair)  )*  )?  \s* \} )
          (?<fieldname> [a-zA-Z0-9\_\-]+ )
          (?<json>      \s* (?: (?&number) | (?&boolean) | (?&string) | (?&array) | (?&object) )  )
          (?<fieldlist> (?: (?&fieldname) (?: , (?&fieldname) )+ )+ )  
        )
        (?'actiontag'
          \@(?&fieldname)
        )
        (?:\=
          (?'params'
            (?:
              (?'match_list'(?&fieldlist))
              |
              (?'match_json'(?&json))
              |
              (?'match_string'(?:[[:alnum:]\_\-]+))
            )
          )
        )?/ixm";

        preg_match_all($re, $string, $matches);

        // Return false if none are found
        if (count($matches['actiontag']) == 0) return false;

        $results = array();

        foreach ($matches['actiontag'] as $i => $tag) {
            $tag = strtoupper($tag);
            if ($tag_only && ($tag != strtoupper($tag_only))) continue;
            $results[] = array(
                'actiontag' => $tag,
                'params' => $matches['params'][$i]
            );
        }
        return $results;
    }
}