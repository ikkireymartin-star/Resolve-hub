<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Community Reports | ResolveHub</title>
    <meta name="description" content="Browse and filter recent community reports submitted through ResolveHub.">
    <style>
        :root {
            --bg: #f3f6fb;
            --surface: #ffffff;
            --surface-alt: #edf4ff;
            --primary: #0f4c81;
            --primary-dark: #0a3b61;
            --text: #172033;
            --muted: #4b586a;
            --border: #dfe7f5;
            --focus: #0b57d0;
            --pending-bg: #fef3c7;
            --pending-text: #92400e;
            --progress-bg: #dbeafe;
            --progress-text: #1d4ed8;
            --resolved-bg: #dcfce7;
            --resolved-text: #166534;
            --rejected-bg: #fee2e2;
            --rejected-text: #991b1b;
            --shadow: 0 18px 38px rgba(14, 32, 51, 0.08);
        }

        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            margin: 0;
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.6;
        }
        a, button, input, select { font: inherit; }
        a { color: var(--primary); }
        .skip-link {
            position: absolute;
            left: 1rem;
            top: -3rem;
            z-index: 50;
            padding: 0.75rem 1rem;
            border-radius: 0.5rem;
            background: var(--primary);
            color: #fff;
            text-decoration: none;
            font-weight: 700;
        }
        .skip-link:focus { top: 1rem; }
        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible {
            outline: 3px solid var(--focus);
            outline-offset: 3px;
        }
        .site-header {
            background: #fff;
            border-bottom: 1px solid var(--border);
        }
        .container {
            max-width: 1100px;
            margin: 0 auto;
            padding: 0 1rem;
        }
        .nav {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            min-height: 4.75rem;
        }
        .brand {
            color: var(--text);
            text-decoration: none;
            font-size: 1.2rem;
            font-weight: 800;
        }
        .nav-links {
            display: flex;
            align-items: center;
            gap: 1rem;
            flex-wrap: wrap;
        }
        .nav-links a {
            text-decoration: none;
            color: var(--muted);
            font-weight: 600;
        }
        .nav-links a:hover { color: var(--primary); }
        .page-shell {
            padding: 2rem 0 4rem;
        }
        .title-row {
            display: flex;
            align-items: end;
            justify-content: space-between;
            gap: 1rem;
            flex-wrap: wrap;
            margin-bottom: 1rem;
        }
        h1 {
            margin: 0;
            font-size: clamp(2rem, 4vw, 3rem);
            letter-spacing: -0.04em;
        }
        .subtitle {
            margin: 0.35rem 0 0;
            color: var(--muted);
        }
        .toolbar {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(180px, 220px) auto auto;
            gap: 1rem;
            align-items: end;
            margin: 1.75rem 0;
            padding: 1.1rem;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 1rem;
            box-shadow: var(--shadow);
        }
        .field {
            display: flex;
            flex-direction: column;
            gap: 0.4rem;
        }
        .field label {
            font-size: 0.9rem;
            font-weight: 700;
            color: var(--text);
        }
        .field input,
        .field select {
            min-height: 2.9rem;
            padding: 0.75rem 0.9rem;
            border: 1px solid var(--border);
            border-radius: 0.8rem;
            background: #fff;
            color: var(--text);
        }
        .primary-btn,
        .secondary-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 2.9rem;
            padding: 0.75rem 1.1rem;
            border-radius: 0.8rem;
            border: none;
            text-decoration: none;
            font-weight: 700;
            cursor: pointer;
        }
        .primary-btn {
            background: var(--primary);
            color: #fff;
        }
        .secondary-btn {
            background: var(--surface-alt);
            color: var(--primary-dark);
            border: 1px solid var(--border);
        }
        .danger-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 2.4rem;
            padding: 0.45rem 0.8rem;
            border: 1px solid #fecaca;
            border-radius: 0.65rem;
            background: #fff;
            color: #b91c1c;
            font-weight: 700;
            cursor: pointer;
        }
        .notice {
            margin: 1rem 0;
            padding: 0.85rem 1rem;
            border: 1px solid #bbf7d0;
            border-radius: 0.75rem;
            background: #f0fdf4;
            color: #166534;
        }
        .validation-errors {
            margin: 1rem 0;
            padding: 0.85rem 1rem 0.85rem 2rem;
            border: 1px solid #fecaca;
            border-radius: 0.75rem;
            background: #fef2f2;
            color: #991b1b;
        }
        .report-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.6rem;
            margin-top: 1rem;
        }
        .report-actions form { margin: 0; }
        .report-list {
            display: grid;
            gap: 1rem;
        }
        .report-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 1rem;
            padding: 1.25rem;
            box-shadow: var(--shadow);
        }
        .report-card h2 {
            margin: 0 0 0.5rem;
            font-size: 1.25rem;
            letter-spacing: -0.02em;
        }
        .report-card p {
            margin: 0;
            color: var(--muted);
        }
        .report-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem 1rem;
            margin-top: 0.8rem;
            color: var(--muted);
            font-size: 0.95rem;
        }
        .status-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.35rem 0.7rem;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.02em;
            margin-bottom: 0.8rem;
        }
        .status-pending {
            background: var(--pending-bg);
            color: var(--pending-text);
        }
        .status-progress {
            background: var(--progress-bg);
            color: var(--progress-text);
        }
        .status-resolved {
            background: var(--resolved-bg);
            color: var(--resolved-text);
        }
        .status-rejected {
            background: var(--rejected-bg);
            color: var(--rejected-text);
        }
        .empty {
            padding: 1.5rem;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 1rem;
            color: var(--muted);
        }
        .pagination {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.4rem;
            margin-top: 1.5rem;
            flex-wrap: wrap;
        }
        .pagination a,
        .pagination span {
            padding: 0.6rem 0.8rem;
            min-width: 2.5rem;
            text-align: center;
            border-radius: 0.7rem;
            border: 1px solid var(--border);
            background: var(--surface);
            text-decoration: none;
            color: var(--text);
        }
        .pagination .current {
            background: var(--primary);
            color: #fff;
            border-color: var(--primary);
        }
        @media (max-width: 760px) {
            .toolbar {
                grid-template-columns: 1fr;
            }
            .title-row {
                align-items: flex-start;
            }
        }
    </style>
</head>
<body>
    <a class="skip-link" href="#main-content">Skip to main content</a>

    <header class="site-header">
        <div class="container nav" aria-label="Main site navigation">
            <a class="brand" href="<?php echo e(route('home')); ?>">ResolveHub</a>
            <nav class="nav-links" aria-label="Main navigation">
                <a href="<?php echo e(route('home')); ?>">Home</a>
                <a href="<?php echo e(route('reports.index')); ?>" aria-current="page">Reports</a>
                <span><?php echo e(auth()->user()->name); ?></span>
                <form method="POST" action="<?php echo e(route('logout')); ?>">
                    <?php echo csrf_field(); ?>
                    <button class="secondary-btn" type="submit">Sign out</button>
                </form>
            </nav>
        </div>
    </header>

    <main id="main-content" class="container page-shell">
        <div class="title-row">
            <div>
                <h1>Community reports</h1>
                <p class="subtitle">Recent resident submissions and service updates across the community.</p>
            </div>
            <a class="primary-btn" href="<?php echo e(route('reports.create')); ?>">Submit a report</a>
        </div>

        <?php if(session('success')): ?>
            <p class="notice" role="status"><?php echo e(session('success')); ?></p>
        <?php endif; ?>

        <?php if($errors->any()): ?>
            <ul class="validation-errors" role="alert">
                <?php $__currentLoopData = $errors->all(); $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $error): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                    <li><?php echo e($error); ?></li>
                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
            </ul>
        <?php endif; ?>

        <form class="toolbar" method="GET" action="<?php echo e(route('reports.index')); ?>" aria-label="Search reports and filter by status">
            <div class="field">
                <label for="search">Search reports</label>
                <input id="search" name="search" type="search" value="<?php echo e(old('search', request('search'))); ?>" placeholder="Search title, description, location, or category">
            </div>

            <div class="field">
                <label for="status">Status</label>
                <select id="status" name="status" aria-label="Filter status">
                    <option value="All" <?php echo e(request('status', 'All') === 'All' ? 'selected' : ''); ?>>All statuses</option>
                    <option value="Pending" <?php echo e(request('status') === 'Pending' ? 'selected' : ''); ?>>Pending</option>
                    <option value="In Progress" <?php echo e(request('status') === 'In Progress' ? 'selected' : ''); ?>>In Progress</option>
                    <option value="Resolved" <?php echo e(request('status') === 'Resolved' ? 'selected' : ''); ?>>Resolved</option>
                    <option value="Rejected" <?php echo e(request('status') === 'Rejected' ? 'selected' : ''); ?>>Rejected</option>
                </select>
            </div>

            <button class="primary-btn" type="submit">Apply filters</button>

            <?php if(request()->hasAny(['search', 'status']) && (request('search') !== null || request('status') !== null)): ?>
                <a class="secondary-btn" href="<?php echo e(route('reports.index')); ?>">Clear filters</a>
            <?php endif; ?>
        </form>

        <section aria-live="polite">
            <?php $__empty_1 = true; $__currentLoopData = $reports; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $report): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
                <article class="report-card" aria-label="Report for <?php echo e($report->title); ?>">
                    <?php
                        $statusClass = match ($report->status) {
                            'Pending' => 'status-pending',
                            'In Progress' => 'status-progress',
                            'Resolved' => 'status-resolved',
                            'Rejected' => 'status-rejected',
                            default => 'status-pending',
                        };
                    ?>

                    <div class="status-pill <?php echo e($statusClass); ?>"><?php echo e($report->status); ?></div>
                    <h2><?php echo e($report->title); ?></h2>
                    <p><?php echo e($report->description); ?></p>

                    <div class="report-meta">
                        <span><strong>Category:</strong> <?php echo e($report->category); ?></span>
                        <span><strong>Location:</strong> <?php echo e($report->location); ?></span>
                        <span><strong>Priority:</strong> <?php echo e($report->priority); ?></span>
                    </div>

                    <?php if(in_array(auth()->user()->role, ['staff', 'official', 'admin'], true)): ?>
                        <div class="report-actions" aria-label="Actions for <?php echo e($report->title); ?>">
                            <a class="secondary-btn" href="<?php echo e(route('reports.edit', $report)); ?>">Edit report</a>
                            <form method="POST" action="<?php echo e(route('reports.destroy', $report)); ?>" onsubmit="return confirm('Delete this report? This action cannot be undone.');">
                                <?php echo csrf_field(); ?>
                                <?php echo method_field('DELETE'); ?>
                                <button class="danger-btn" type="submit">Delete report</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
                <p class="empty">No reports match the current search. Try adjusting the filters or clearing them to see all reports.</p>
            <?php endif; ?>
        </section>

        <nav class="pagination" aria-label="Report pagination">
            <?php echo e($reports->links()); ?>

        </nav>
    </main>
</body>
</html>
<?php /**PATH C:\xampp\htdocs\ResolveHub_Web\ResolveHub_Web_Laravel\resources\views/reports/index.blade.php ENDPATH**/ ?>