<?php
declare(strict_types=1);

$form = [
    'host'     => '',
    'port'     => '3306',
    'database' => '',
    'username' => '',
    'timeout'  => '3',
];

$password = '';
$result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['host']     = trim((string) ($_POST['host'] ?? ''));
    $form['port']     = trim((string) ($_POST['port'] ?? '3306'));
    $form['database'] = trim((string) ($_POST['database'] ?? ''));
    $form['username'] = trim((string) ($_POST['username'] ?? ''));
    $form['timeout']  = trim((string) ($_POST['timeout'] ?? '3'));
    $password         = (string) ($_POST['password'] ?? '');

    $portVal    = filter_var($form['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $timeoutVal = filter_var($form['timeout'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);

    if ($form['host'] === '') {
        $result = [
            'ok'      => false,
            'message' => 'Host is required.',
            'elapsed' => 0.0,
        ];
    } elseif ($portVal === false) {
        $result = [
            'ok'      => false,
            'message' => 'Port must be a valid number between 1 and 65535.',
            'elapsed' => 0.0,
        ];
    } elseif ($timeoutVal === false) {
        $result = [
            'ok'      => false,
            'message' => 'Timeout must be a valid number of seconds between 1 and 60.',
            'elapsed' => 0.0,
        ];
    } elseif ($form['username'] === '') {
        $result = [
            'ok'      => false,
            'message' => 'Username is required.',
            'elapsed' => 0.0,
        ];
    } else {
        $dbName = $form['database'] !== '' ? $form['database'] : null;
        $start = microtime(true);

        mysqli_report(MYSQLI_REPORT_OFF);
        $mysqli = mysqli_init();

        if ($mysqli === false) {
            $result = [
                'ok'      => false,
                'message' => 'Failed to initialize MySQLi.',
                'elapsed' => round((microtime(true) - $start) * 1000, 2),
            ];
        } else {
            $mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, $timeoutVal);

            $connected = @$mysqli->real_connect(
                $form['host'],
                $form['username'],
                $password,
                $dbName,
                $portVal
            );

            $elapsedMs = round((microtime(true) - $start) * 1000, 2);

            if (!$connected) {
                $errno = $mysqli->connect_errno;
                $error = $mysqli->connect_error;
                $mysqli->close();

                $result = [
                    'ok'      => false,
                    'message' => sprintf('Connection failed (%d): %s', $errno, $error),
                    'elapsed' => $elapsedMs,
                ];
            } else {
                $serverInfo = $mysqli->server_info;
                $hostInfo = $mysqli->host_info;
                $queryResult = $mysqli->query('SELECT CURRENT_USER() AS active_user, DATABASE() AS active_db');
                $row = $queryResult ? $queryResult->fetch_assoc() : [];
                if ($queryResult instanceof mysqli_result) {
                    $queryResult->free();
                }
                $mysqli->close();

                $result = [
                    'ok'          => true,
                    'message'     => 'Connected successfully.',
                    'elapsed'     => $elapsedMs,
                    'server_info' => $serverInfo,
                    'host_info'   => $hostInfo,
                    'active_user' => (string) ($row['active_user'] ?? ''),
                    'active_db'   => (string) ($row['active_db'] ?? ''),
                ];
            }
        }
    }
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Remote MySQL Connection Tester</title>
  <style>
    :root {
      color-scheme: light;
      --bg: #f4f6f8;
      --card: #ffffff;
      --text: #18222f;
      --muted: #556575;
      --border: #d5dde5;
      --accent: #0f5c9c;
      --accent-hover: #0b4677;
      --ok-bg: #edf7ed;
      --ok-border: #8bc48d;
      --ok-text: #1b5e20;
      --err-bg: #fdecea;
      --err-border: #e28a84;
      --err-text: #8e1b15;
    }

    * { box-sizing: border-box; }

    body {
      margin: 0;
      padding: 2rem 1rem;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
      background: var(--bg);
      color: var(--text);
      line-height: 1.5;
    }

    .container {
      max-width: 640px;
      margin: 0 auto;
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 10px;
      padding: 1.75rem;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
    }

    h1 {
      margin: 0 0 0.35rem;
      font-size: 1.35rem;
    }

    .subtitle {
      margin: 0 0 1.5rem;
      color: var(--muted);
      font-size: 0.92rem;
    }

    .grid {
      display: grid;
      grid-template-columns: 1fr 140px;
      gap: 1rem;
    }

    .field {
      margin-bottom: 1rem;
    }

    label {
      display: block;
      font-weight: 600;
      font-size: 0.88rem;
      margin-bottom: 0.35rem;
    }

    input[type="text"],
    input[type="password"],
    input[type="number"] {
      width: 100%;
      padding: 0.55rem 0.7rem;
      border: 1px solid var(--border);
      border-radius: 6px;
      font-size: 0.95rem;
      color: var(--text);
      background: #fff;
    }

    input:focus {
      outline: 2px solid rgba(15, 92, 156, 0.25);
      border-color: var(--accent);
    }

    .actions {
      display: flex;
      gap: 0.75rem;
      align-items: center;
      margin-top: 0.5rem;
    }

    button {
      padding: 0.65rem 1.2rem;
      border: 0;
      border-radius: 6px;
      background: var(--accent);
      color: #fff;
      font-weight: 600;
      font-size: 0.95rem;
      cursor: pointer;
    }

    button:hover {
      background: var(--accent-hover);
    }

    .notice {
      margin-top: 1.5rem;
      padding: 1rem;
      border-radius: 8px;
      border: 1px solid;
      font-size: 0.92rem;
    }

    .notice.ok {
      background: var(--ok-bg);
      border-color: var(--ok-border);
      color: var(--ok-text);
    }

    .notice.err {
      background: var(--err-bg);
      border-color: var(--err-border);
      color: var(--err-text);
    }

    dl {
      margin: 0.75rem 0 0;
      display: grid;
      grid-template-columns: max-content 1fr;
      gap: 0.35rem 1rem;
    }

    dt { font-weight: 600; }
    dd { margin: 0; word-break: break-word; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }

    @media (max-width: 520px) {
      .grid { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>
  <main class="container">
    <h1>Remote MySQL Connection Tester</h1>
    <p class="subtitle">Test network reachability, port access, and account authentication against a MySQL or MariaDB server.</p>

    <form method="post" action="" autocomplete="off">
      <div class="grid">
        <div class="field">
          <label for="host">Host / IP Address</label>
          <input id="host" name="host" type="text" required value="<?= h($form['host']) ?>" placeholder="db.example.com">
        </div>
        <div class="field">
          <label for="port">Port</label>
          <input id="port" name="port" type="number" min="1" max="65535" required value="<?= h($form['port']) ?>">
        </div>
      </div>

      <div class="field">
        <label for="database">Database Name (optional)</label>
        <input id="database" name="database" type="text" value="<?= h($form['database']) ?>" placeholder="Leave blank to test server login only">
      </div>

      <div class="grid">
        <div class="field">
          <label for="username">Username</label>
          <input id="username" name="username" type="text" required value="<?= h($form['username']) ?>" placeholder="db_user">
        </div>
        <div class="field">
          <label for="timeout">Timeout (sec)</label>
          <input id="timeout" name="timeout" type="number" min="1" max="60" required value="<?= h($form['timeout']) ?>">
        </div>
      </div>

      <div class="field">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" value="" placeholder="Enter password">
      </div>

      <div class="actions">
        <button type="submit">Test Connection</button>
      </div>
    </form>

    <?php if ($result !== null): ?>
      <section class="notice <?= $result['ok'] ? 'ok' : 'err' ?>" aria-live="polite">
        <strong><?= h($result['message']) ?></strong>
        <dl>
          <dt>Elapsed</dt>
          <dd><?= h((string) $result['elapsed']) ?> ms</dd>
          <?php if ($result['ok']): ?>
            <dt>Server Version</dt>
            <dd><?= h($result['server_info']) ?></dd>
            <dt>Transport</dt>
            <dd><?= h($result['host_info']) ?></dd>
            <dt>Authenticated As</dt>
            <dd><?= h($result['active_user']) ?></dd>
            <dt>Selected Database</dt>
            <dd><?= h($result['active_db'] !== '' ? $result['active_db'] : '(none)') ?></dd>
          <?php endif; ?>
        </dl>
      </section>
    <?php endif; ?>
  </main>
</body>
</html>
