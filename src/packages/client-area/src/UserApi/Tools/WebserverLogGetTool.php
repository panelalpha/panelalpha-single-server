<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `webserver_log_get`: one of a project's web server log files.
 */
final class WebserverLogGetTool extends RouteTool
{
    public const string NAME = 'webserver_log_get';

    public const string ROUTE = 'client-area.projects.webserver_logs.show';

    public const string TOOLSET = 'domainlogfiles';

    /**
     * How a paged read pages. The route pages a log by bytes from its end
     * (LogWindow), and `size` is the file size page 1 answered, so the later
     * pages stay put while the log grows. A page is a byte window, not a
     * number of lines. The PHP error log pages the same way.
     */
    public const string PAGED = 'A page is about 16 KiB of the log (`window` bytes), page 1 the newest; the answer\'s `pages` counts them and `size` is the log\'s size in bytes that the pages are counted on. A line too long for one page is cut with `…` and goes on at the start of the next newer page.';

    public const string PAGE = 'A page of the log, from 1 (the newest); leave it out for the end of the log as one text.';

    public const string SIZE = 'Not a page length: the log\'s size in bytes as page 1 answered it (`size`). Send it back with the later pages so their numbers stay put while the log grows; leave it out on page 1.';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a web server log',
            'description' => 'Read one of a project\'s web server log files: the end of it, or one page. '.self::PAGED,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'filename' => ['type' => 'string', 'description' => 'The file, as webserver_log_list answers it.'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => self::PAGE],
                    'size' => ['type' => 'integer', 'minimum' => 0, 'description' => self::SIZE],
                ],
                'required' => ['name', 'filename'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
