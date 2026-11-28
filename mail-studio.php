<?php
/**
 * Plugin Name: Почтовая студия — воронки WordPress
 * Description: Редактор событийных цепочек и кампаний через wp_mail.
 * Version: 1.0.0
 * Requires PHP: 7.4
 * Requires at least: 6.2
 * License: GPL-2.0-or-later
 */
defined("ABSPATH") || exit();
final class MSF_Studio
{
    const TYPE = "msf_flow",
        TICK = "msf_tick",
        API = "mail-studio/v1";
    static function init()
    {
        add_action("init", function () {
            register_post_type(self::TYPE, [
                "public" => false,
                "show_ui" => false,
                "supports" => ["title", "editor"],
            ]);
        });
        add_filter("cron_schedules", function ($s) {
            $s["msf_min"] = [
                "interval" => 60,
                "display" => "Mail Studio: 1 min",
            ];
            return $s;
        });
        add_action(self::TICK, [__CLASS__, "work"]);
        add_action("rest_api_init", [__CLASS__, "routes"]);
        add_action("admin_menu", function () {
            $h = add_menu_page(
                "Почтовая студия",
                "Почтовая студия",
                "manage_options",
                "msf",
                function () {
                    echo '<div class="wrap"><div id="msf-root">Загрузка редактора…</div></div>';
                },
                "dashicons-email-alt",
            );
            add_action("load-" . $h, function () {
                add_action("admin_enqueue_scripts", function () {
                    wp_enqueue_style(
                        "msf",
                        plugins_url("assets/app.css", __FILE__),
                        [],
                        "1.0.0",
                    );
                    wp_enqueue_script(
                        "msf",
                        plugins_url("assets/app.js", __FILE__),
                        [],
                        "1.0.0",
                        true,
                    );
                    wp_localize_script("msf", "MSF", [
                        "url" => rest_url(self::API . "/"),
                        "nonce" => wp_create_nonce("wp_rest"),
                        "tz" => wp_timezone_string(),
                    ]);
                });
            });
        });
        add_action(
            "user_register",
            function ($id) {
                $u = get_userdata($id);
                if ($u) {
                    self::event(
                        "register",
                        [
                            "email" => $u->user_email,
                            "name" => $u->display_name,
                            "role" => implode(",", $u->roles),
                        ],
                        "u" . $id,
                    );
                }
            },
            20,
        );
        add_action("woocommerce_checkout_order_processed", function ($id) {
            self::order(wc_get_order($id));
        });
        add_action("woocommerce_store_api_checkout_order_processed", [
            __CLASS__,
            "order",
        ]);
        add_action(
            "woocommerce_order_status_changed",
            function ($id, $from, $to, $o) {
                self::order($o, "status", wp_generate_uuid4());
            },
            10,
            4,
        );
        add_action("wpcf7_mail_sent", function ($f) {
            $s = WPCF7_Submission::get_instance();
            if (!$s) {
                return;
            }
            $p = $s->get_posted_data();
            foreach ($f->scan_form_tags(["basetype" => "email"]) as $tag) {
                $v = $p[$tag->name] ?? "";
                if (is_string($v) && is_email($v)) {
                    self::event(
                        "cf7",
                        [
                            "email" => $v,
                            "form_id" => (string) $f->id(),
                            "name" => sanitize_text_field(
                                is_string($p["your-name"] ?? null)
                                    ? $p["your-name"]
                                    : "",
                            ),
                        ],
                        wp_generate_uuid4(),
                    );
                    break;
                }
            }
        });
        add_action("admin_post_nopriv_msf_unsub", [__CLASS__, "unsubscribe"]);
        add_action("admin_post_msf_unsub", [__CLASS__, "unsubscribe"]);
    }
    static function install()
    {
        global $wpdb;
        require_once ABSPATH . "wp-admin/includes/upgrade.php";
        $t = $wpdb->prefix . "msf_jobs";
        $c = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $t (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 flow_id bigint unsigned NOT NULL,
 event_key char(64) NOT NULL,
 payload longtext NOT NULL,
 graph longtext NOT NULL,
 node varchar(64) NOT NULL,
 due bigint NOT NULL,
 state varchar(16) NOT NULL,
 attempts int NOT NULL DEFAULT 0,
 note text NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY idem (event_key),
 KEY ready (state,due),
 KEY flow_id (flow_id)
 ) $c;");
        dbDelta("CREATE TABLE {$wpdb->prefix}msf_stop (
 addr char(64) NOT NULL,
 PRIMARY KEY  (addr)
 ) $c;");
        if (!wp_next_scheduled(self::TICK)) {
            wp_schedule_event(time(), "msf_min", self::TICK);
        }
    }
    static function order($o, $kind = "order", $key = "")
    {
        if (!$o) {
            return;
        }
        self::event(
            $kind,
            [
                "email" => $o->get_billing_email(),
                "name" => $o->get_billing_first_name(),
                "order_id" => (string) $o->get_id(),
                "total" => $o->get_total(),
                "status" => $o->get_status(),
            ],
            $key ?: "o" . $o->get_id(),
        );
    }
    static function flows($active = false)
    {
        return get_posts([
            "post_type" => self::TYPE,
            "post_status" => $active ? "publish" : ["draft", "publish"],
            "numberposts" => -1,
            "orderby" => "ID",
            "order" => "DESC",
        ]);
    }
    static function event($kind, $ctx, $key)
    {
        if (!is_email($ctx["email"] ?? "")) {
            return;
        }
        foreach (self::flows(true) as $p) {
            $g = json_decode(get_post_meta($p->ID, "_msf_graph", true), true);
            if (!$g) {
                continue;
            }
            foreach ($g["nodes"] as $n) {
                if ($n["type"] === "trigger" && $n["data"]["event"] === $kind) {
                    if (
                        !empty($n["data"]["filter"]) &&
                        (string) ($ctx[
                            $kind === "cf7"
                                ? "form_id"
                                : ($kind === "register"
                                    ? "role"
                                    : "status")
                        ] ?? "") !== $n["data"]["filter"]
                    ) {
                        break;
                    }
                    if (
                        apply_filters(
                            "msf_allow_enrollment",
                            true,
                            $kind,
                            $ctx,
                            $p->ID,
                        )
                    ) {
                        self::enqueue($p, $g, $n["id"], $ctx, $key);
                    }
                    break;
                }
            }
        }
    }
    static function enqueue($p, $g, $node, $ctx, $key)
    {
        global $wpdb;
        $ctx["email"] = strtolower(trim($ctx["email"]));
        $t = $wpdb->prefix . "msf_jobs";
        $hash = hash("sha256", $p->ID . "|" . $key . "|" . $ctx["email"]);
        if (
            $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM $t WHERE event_key=%s", $hash),
            )
        ) {
            return false;
        }
        return (bool) $wpdb->insert($t, [
            "flow_id" => $p->ID,
            "event_key" => $hash,
            "payload" => wp_json_encode($ctx),
            "graph" => wp_json_encode($g),
            "node" => $node,
            "due" => time(),
            "state" => "waiting",
            "note" => "В очереди",
        ]);
    }
    static function signature($e)
    {
        return hash_hmac("sha256", "msf-stop:" . $e, wp_salt("auth"));
    }
    static function unsubscribe()
    {
        global $wpdb;
        $e = sanitize_email(wp_unslash($_REQUEST["email"] ?? ""));
        $sig = sanitize_text_field(wp_unslash($_REQUEST["sig"] ?? ""));
        if (!is_email($e) || !hash_equals(self::signature($e), $sig)) {
            wp_die("Неверная ссылка.");
        }
        nocache_headers();
        header("Content-Type: text/html; charset=UTF-8");
        header("Referrer-Policy: no-referrer");
        if ($_SERVER["REQUEST_METHOD"] === "POST") {
            if (
                false ===
                $wpdb->replace($wpdb->prefix . "msf_stop", [
                    "addr" => hash("sha256", $e),
                ])
            ) {
                wp_die("Не удалось сохранить, повторите позднее.");
            }
            echo "Вы отписаны от писем Почтовой студии.";
        } else {
            echo '<form method="post"><p>Отписаться от писем этого сайта?</p><button>Подтвердить отписку</button></form>';
        }
        exit();
    }
    static function render($s, $ctx, $html = false)
    {
        return preg_replace_callback(
            "/\{\{(email|name|order_id|total|status|role|form_id|unsubscribe_url)\}\}/",
            function ($m) use ($ctx, $html) {
                $v = (string) ($ctx[$m[1]] ?? "");
                return $html ? esc_html($v) : $v;
            },
            $s,
        );
    }
    static function work()
    {
        global $wpdb;
        $t = $wpdb->prefix . "msf_jobs";
        $now = time();
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE $t SET state='uncertain',note='Обработка прервана. Проверьте журнал SMTP/вебхука.' WHERE state='working' AND due<%d",
                $now - 600,
            ),
        );
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $t WHERE state IN ('done','failed','stopped','uncertain') AND due<%d LIMIT 200",
                $now - 30 * DAY_IN_SECONDS,
            ),
        );
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT j.id FROM $t j JOIN {$wpdb->posts} p ON p.ID=j.flow_id WHERE j.state='waiting' AND j.due<=%d AND p.post_status='publish' ORDER BY j.due,j.id LIMIT 25",
                $now,
            ),
        );
        $start = microtime(true);
        foreach ($ids as $id) {
            if (microtime(true) - $start > 18) {
                break;
            }
            if (
                1 !==
                $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE $t SET state='working',due=%d WHERE id=%d AND state='waiting' AND due<=%d",
                        time(),
                        $id,
                        time(),
                    ),
                )
            ) {
                continue;
            }
            $j = $wpdb->get_row(
                $wpdb->prepare("SELECT * FROM $t WHERE id=%d", $id),
            );
            if (!$j) {
                continue;
            }
            $out = [
                "state" => "failed",
                "note" => "Неизвестная ошибка",
                "due" => time(),
            ];
            try {
                $g = json_decode($j->graph, true);
                $ctx = json_decode($j->payload, true);
                $map = array_column($g["nodes"], null, "id");
                $branch = "next";
                $node = $j->node;
                $note = $j->note;
                $delay = 0;
                if (
                    $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT addr FROM {$wpdb->prefix}msf_stop WHERE addr=%s",
                            hash("sha256", $ctx["email"]),
                        ),
                    )
                ) {
                    $out = [
                        "state" => "stopped",
                        "note" => "Отписка",
                        "due" => time(),
                    ];
                } else {
                    if ($wpdb->last_error) {
                        throw new Exception("Ошибка проверки отписки");
                    }
                    $n = $map[$node];
                    $d = $n["data"];
                    switch ($n["type"]) {
                        case "delay":
                            $delay =
                                $d["mode"] === "until"
                                    ? max(0, self::dateval($d["at"]) - time())
                                    : (int) $d["minutes"] * 60;
                            $note = "Задержка";
                            break;
                        case "condition":
                            $a = (string) ($ctx[$d["field"]] ?? "");
                            $b = $d["value"];
                            $yes =
                                $d["op"] === "gt"
                                    ? is_numeric($a) &&
                                        is_numeric($b) &&
                                        (float) $a > (float) $b
                                    : ($d["op"] === "contains"
                                        ? strpos($a, $b) !== false
                                        : $a === $b);
                            $branch = $yes ? "yes" : "no";
                            $note = "Условие: " . $branch;
                            break;
                        case "email":
                            $ctx["unsubscribe_url"] = add_query_arg(
                                [
                                    "action" => "msf_unsub",
                                    "email" => $ctx["email"],
                                    "sig" => self::signature($ctx["email"]),
                                ],
                                admin_url("admin-post.php"),
                            );
                            $body = self::render($d["body"], $ctx, true);
                            if (
                                strpos($d["body"], "{{unsubscribe_url}}") ===
                                false
                            ) {
                                $body .=
                                    '<p><a href="' .
                                    esc_url($ctx["unsubscribe_url"]) .
                                    '">Отписаться</a></p>';
                            }
                            if (
                                !wp_mail(
                                    $ctx["email"],
                                    sanitize_text_field(
                                        self::render($d["subject"], $ctx),
                                    ),
                                    $body,
                                    ["Content-Type: text/html; charset=UTF-8"],
                                )
                            ) {
                                throw new Exception("wp_mail вернул false");
                            }
                            $note = "Письмо принято wp_mail";
                            break;
                        case "webhook":
                            $r = wp_safe_remote_post($d["url"], [
                                "timeout" => 7,
                                "redirection" => 0,
                                "limit_response_size" => 1024,
                                "headers" => [
                                    "Content-Type" => "application/json",
                                    "Idempotency-Key" =>
                                        $j->event_key . "-" . $node,
                                ],
                                "body" => wp_json_encode($ctx),
                            ]);
                            if (is_wp_error($r)) {
                                throw new Exception(
                                    "HTTP: " . $r->get_error_code(),
                                );
                            }
                            $code = wp_remote_retrieve_response_code($r);
                            if ($code < 200 || $code >= 300) {
                                throw new Exception("HTTP " . $code);
                            }
                            $note = "Webhook HTTP " . $code;
                            break;
                    }
                    $next = "";
                    foreach ($g["edges"] as $e) {
                        if (
                            $e["source"] === $node &&
                            ($e["sourceHandle"] ?? "next") === $branch
                        ) {
                            $next = $e["target"];
                            break;
                        }
                    }
                    $out = [
                        "state" => $next ? "waiting" : "done",
                        "node" => $next ?: $node,
                        "attempts" => 0,
                        "note" => $note,
                        "due" => time() + $delay,
                    ];
                }
            } catch (Throwable $e) {
                $a = $j->attempts + 1;
                $out = [
                    "state" => $a < 3 ? "waiting" : "failed",
                    "attempts" => $a,
                    "due" => time() + 60 * $a,
                    "note" => substr($e->getMessage(), 0, 180),
                ];
            }
            $wpdb->update($t, $out, ["id" => $id, "state" => "working"]);
        }
    }
    static function dateval($v)
    {
        $dt = DateTimeImmutable::createFromFormat(
            "!Y-m-d\TH:i",
            $v,
            wp_timezone(),
        );
        return $dt && $dt->format("Y-m-d\TH:i") === $v
            ? $dt->getTimestamp()
            : 0;
    }
    static function check($g, $live)
    {
        if (
            !is_array($g) ||
            !is_array($g["nodes"] ?? null) ||
            !is_array($g["edges"] ?? null) ||
            count($g["nodes"]) > 100 ||
            strlen(wp_json_encode($g)) > 600000
        ) {
            throw new Exception("Граф слишком велик или повреждён.");
        }
        $nodes = [];
        $starts = [];
        $links = [];
        foreach ($g["nodes"] as $n) {
            $id = $n["id"] ?? "";
            $k = $n["type"] ?? "";
            $d = $n["data"] ?? null;
            if (
                !is_string($id) ||
                !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,60}$/D', $id) ||
                isset($nodes[$id]) ||
                !in_array(
                    $k,
                    ["trigger", "delay", "condition", "email", "webhook"],
                    true,
                ) ||
                !is_array($d) ||
                !is_numeric($n["position"]["x"] ?? null) ||
                !is_numeric($n["position"]["y"] ?? null)
            ) {
                throw new Exception("Повреждён блок.");
            }
            foreach ($d as $v) {
                if (!is_scalar($v)) {
                    throw new Exception("Неверные настройки блока.");
                }
            }
            $nodes[$id] = $k;
            if ($k === "trigger") {
                $starts[] = $id;
            }
            if (!$live) {
                continue;
            }
            if (
                $k === "trigger" &&
                !in_array(
                    $d["event"] ?? "",
                    [
                        "register",
                        "order",
                        "status",
                        "cf7",
                        "campaign",
                        "incoming",
                    ],
                    true,
                )
            ) {
                throw new Exception("Выберите событие.");
            }
            if (
                $k === "email" &&
                (trim($d["subject"] ?? "") === "" ||
                    trim($d["body"] ?? "") === "")
            ) {
                throw new Exception("Заполните тему и HTML письма.");
            }
            if (
                $k === "webhook" &&
                (!wp_http_validate_url($d["url"] ?? "") ||
                    strpos($d["url"], "https://") !== 0)
            ) {
                throw new Exception("Нужен публичный HTTPS URL.");
            }
            if (
                $k === "delay" &&
                !(($d["mode"] ?? "") === "until"
                    ? self::dateval($d["at"] ?? "")
                    : $d["mode"] === "minutes" &&
                        ctype_digit((string) ($d["minutes"] ?? "")) &&
                        $d["minutes"] <= 525600)
            ) {
                throw new Exception("Проверьте задержку.");
            }
            if (
                $k === "condition" &&
                (!in_array(
                    $d["field"] ?? "",
                    [
                        "total",
                        "status",
                        "role",
                        "form_id",
                        "email",
                        "order_id",
                        "name",
                    ],
                    true,
                ) ||
                    !in_array($d["op"] ?? "", ["gt", "eq", "contains"], true) ||
                    trim($d["value"] ?? "") === "")
            ) {
                throw new Exception("Заполните условие.");
            }
        }
        foreach ($g["edges"] as $e) {
            $a = $e["source"];
            $b = $e["target"];
            $h = $e["sourceHandle"] ?? "next";
            if (
                !isset($nodes[$a], $nodes[$b]) ||
                $nodes[$b] === "trigger" ||
                !in_array(
                    $h,
                    $nodes[$a] === "condition" ? ["yes", "no"] : ["next"],
                    true,
                ) ||
                isset($links[$a][$h])
            ) {
                throw new Exception("Проверьте связи.");
            }
            $links[$a][$h] = $b;
        }
        if (!$live) {
            return;
        }
        if (count($starts) !== 1 || count($nodes) < 2) {
            throw new Exception("Нужны один старт и следующий блок.");
        }
        $seen = [];
        $visit = function ($id) use (&$visit, &$seen, $links, $nodes) {
            if (($seen[$id] ?? 0) === 1) {
                throw new Exception("Циклы запрещены.");
            }
            if (isset($seen[$id])) {
                return;
            }
            $seen[$id] = 1;
            if ($nodes[$id] === "condition" && count($links[$id] ?? []) !== 2) {
                throw new Exception("Соедините обе ветви условия.");
            }
            foreach ($links[$id] ?? [] as $b) {
                $visit($b);
            }
            $seen[$id] = 2;
        };
        $visit($starts[0]);
        if (count($seen) !== count($nodes)) {
            throw new Exception("Есть недоступные блоки.");
        }
    }
    static function routes()
    {
        foreach (
            [
                "flows" => "GET",
                "save" => "POST",
                "delete" => "POST",
                "jobs" => "GET",
                "campaign" => "POST",
                "incoming" => "POST",
            ]
            as $path => $method
        ) {
            register_rest_route(self::API, "/" . $path, [
                "methods" => $method,
                "permission_callback" => function () {
                    return current_user_can("manage_options");
                },
                "callback" => function ($r) use ($path) {
                    global $wpdb;
                    $t = $wpdb->prefix . "msf_jobs";
                    try {
                        $id = absint($r["id"]);
                        $p = $id ? get_post($id) : null;
                        if ($id && (!$p || $p->post_type !== self::TYPE)) {
                            throw new Exception("Воронка не найдена.");
                        }
                        switch ($path) {
                            case "flows":
                                if ($id) {
                                    return [
                                        "id" => $id,
                                        "title" => $p->post_title,
                                        "active" =>
                                            $p->post_status === "publish",
                                        "graph" => json_decode(
                                            get_post_meta(
                                                $p->ID,
                                                "_msf_graph",
                                                true,
                                            ),
                                            true,
                                        ),
                                    ];
                                }
                                return array_map(function ($p) {
                                    return [
                                        "id" => $p->ID,
                                        "title" => $p->post_title,
                                        "active" =>
                                            $p->post_status === "publish",
                                    ];
                                }, self::flows());
                            case "save":
                                $g = $r["graph"];
                                $active = (bool) $r["active"];
                                self::check($g, $active);
                                $res = wp_insert_post(
                                    wp_slash([
                                        "ID" => $id,
                                        "post_type" => self::TYPE,
                                        "post_title" =>
                                            sanitize_text_field($r["title"]) ?:
                                            "Без названия",
                                        "meta_input" => [
                                            "_msf_graph" => wp_json_encode(
                                                $g,
                                                JSON_UNESCAPED_UNICODE,
                                            ),
                                        ],
                                        "post_status" => $active
                                            ? "publish"
                                            : "draft",
                                    ]),
                                    true,
                                );
                                if (is_wp_error($res)) {
                                    throw new Exception(
                                        $res->get_error_message(),
                                    );
                                }
                                return ["id" => $res];
                            case "delete":
                                if (!$p || $p->post_status === "publish") {
                                    throw new Exception(
                                        "Сначала поставьте воронку на паузу.",
                                    );
                                }
                                if (!wp_delete_post($id, true)) {
                                    throw new Exception("Ошибка удаления.");
                                }
                                $wpdb->delete($t, ["flow_id" => $id]);
                                return ["ok" => true];
                            case "jobs":
                                return $wpdb->get_results(
                                    $wpdb->prepare(
                                        "SELECT id,state,node,due,attempts,note,payload FROM $t WHERE flow_id=%d ORDER BY id DESC LIMIT 100",
                                        $id,
                                    ),
                                );
                            case "incoming":
                                $email = sanitize_email($r["email"]);
                                $key = sanitize_text_field($r["event_id"]);
                                if (!is_email($email) || !$key) {
                                    throw new Exception(
                                        "Нужны email и event_id.",
                                    );
                                }
                                self::event(
                                    "incoming",
                                    [
                                        "email" => $email,
                                        "name" => sanitize_text_field(
                                            $r["name"] ?? "",
                                        ),
                                    ],
                                    "api-" . $key,
                                );
                                return ["ok" => true];
                            case "campaign":
                                if (!$p || $p->post_status !== "publish") {
                                    throw new Exception("Включите воронку.");
                                }
                                $g = json_decode(
                                    get_post_meta($id, "_msf_graph", true),
                                    true,
                                );
                                $node = "";
                                foreach ($g["nodes"] as $n) {
                                    if (
                                        $n["type"] === "trigger" &&
                                        $n["data"]["event"] === "campaign"
                                    ) {
                                        $node = $n["id"];
                                    }
                                }
                                if (!$node) {
                                    throw new Exception(
                                        "Нужен старт «Ручная рассылка».",
                                    );
                                }
                                $list = array_unique(
                                    preg_split(
                                        "/[\s,;]+/",
                                        trim($r["emails"]),
                                        -1,
                                        PREG_SPLIT_NO_EMPTY,
                                    ),
                                );
                                if (!$list || count($list) > 500) {
                                    throw new Exception(
                                        "Введите от 1 до 500 адресов.",
                                    );
                                }
                                foreach ($list as $e) {
                                    if (!is_email($e)) {
                                        throw new Exception(
                                            "Некорректный адрес: " . $e,
                                        );
                                    }
                                }
                                $key = sanitize_text_field($r["batch"]);
                                if (!$key) {
                                    throw new Exception(
                                        "Нет идентификатора рассылки.",
                                    );
                                }
                                $count = 0;
                                foreach ($list as $e) {
                                    if (
                                        apply_filters(
                                            "msf_allow_enrollment",
                                            true,
                                            "campaign",
                                            ["email" => $e],
                                            $id,
                                        ) &&
                                        self::enqueue(
                                            $p,
                                            $g,
                                            $node,
                                            ["email" => $e],
                                            "batch-" . $key,
                                        )
                                    ) {
                                        $count++;
                                    }
                                }
                                return ["count" => $count];
                        }
                    } catch (Throwable $e) {
                        return new WP_Error("msf_error", $e->getMessage(), [
                            "status" => 400,
                        ]);
                    }
                },
            ]);
        }
    }
}
MSF_Studio::init();
register_activation_hook(__FILE__, ["MSF_Studio", "install"]);
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook(MSF_Studio::TICK);
});
