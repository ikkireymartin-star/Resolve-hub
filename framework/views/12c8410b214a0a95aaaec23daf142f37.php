<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($heading); ?> | ResolveHub</title>
    <style>
        :root {
            --bg: #f3f6fb;
            --surface: #fff;
            --primary: #0f4c81;
            --text: #172033;
            --muted: #4b586a;
            --border: #dfe7f5;
            --focus: #0b57d0;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font: 16px/1.6 system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        a, button, input, select, textarea { font: inherit; }
        a { color: var(--primary); }
        :focus-visible { outline: 3px solid var(--focus); outline-offset: 3px; }
        .site-header { background: var(--surface); border-bottom: 1px solid var(--border); }
        .container { width: min(760px, 100% - 2rem); margin: 0 auto; }
        .nav { display: flex; min-height: 4.5rem; align-items: center; justify-content: space-between; gap: 1rem; }
        .brand { color: var(--text); font-size: 1.2rem; font-weight: 800; text-decoration: none; }
        .nav a:last-child { font-weight: 600; text-decoration: none; }
        main { padding: 2rem 0 4rem; }
        h1 { margin: 0; font-size: clamp(1.9rem, 4vw, 2.5rem); letter-spacing: -0.04em; }
        .subtitle { margin: 0.35rem 0 1.5rem; color: var(--muted); }
        .panel { padding: clamp(1.1rem, 4vw, 2rem); border: 1px solid var(--border); border-radius: 1rem; background: var(--surface); box-shadow: 0 18px 38px rgb(14 32 51 / 8%); }
        .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        .form-grid { display: grid; gap: 1rem; }
        label { display: grid; gap: 0.4rem; font-size: 0.92rem; font-weight: 700; }
        input, select, textarea {
            width: 100%;
            min-height: 2.9rem;
            padding: 0.7rem 0.85rem;
            border: 1px solid var(--border);
            border-radius: 0.75rem;
            background: #fff;
            color: var(--text);
        }
        textarea { min-height: 9rem; resize: vertical; }
        .form-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1rem; }
        .errors { margin: 0 0 1rem; padding: 0.85rem 1rem 0.85rem 2rem; border: 1px solid #fecaca; border-radius: 0.75rem; background: #fef2f2; color: #991b1b; }
        .actions { display: flex; flex-wrap: wrap; gap: 0.75rem; margin-top: 1.4rem; }
        .button {
            display: inline-flex;
            min-height: 2.9rem;
            align-items: center;
            justify-content: center;
            padding: 0.7rem 1.1rem;
            border: 1px solid var(--border);
            border-radius: 0.75rem;
            background: #fff;
            color: var(--text);
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }
        .button-primary { border-color: var(--primary); background: var(--primary); color: #fff; }
        @media (max-width: 560px) {
            .form-row { grid-template-columns: 1fr; }
            .nav { align-items: flex-start; flex-direction: column; justify-content: center; padding: 0.75rem 0; }
        }
    </style>
</head>
<body>
    <header class="site-header">
        <nav class="container nav" aria-label="Main site navigation">
            <a class="brand" href="<?php echo e(route('home')); ?>">ResolveHub</a>
            <a href="<?php echo e(route('reports.index')); ?>">Back to community reports</a>
        </nav>
    </header>

    <main class="container">
        <h1><?php echo e($heading); ?></h1>
        <p class="subtitle">Provide the details below so the community team can review the issue.</p>

        <section class="panel" aria-labelledby="report-form-title">
            <h2 id="report-form-title" class="sr-only"><?php echo e($heading); ?></h2>
            <?php if($errors->any()): ?>
                <ul class="errors" role="alert">
                    <?php $__currentLoopData = $errors->all(); $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $error): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                        <li><?php echo e($error); ?></li>
                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                </ul>
            <?php endif; ?>

            <form method="POST" action="<?php echo e($editing ? route('reports.update', $report) : route('reports.store')); ?>">
                <?php echo csrf_field(); ?>
                <?php if($editing): ?>
                    <?php echo method_field('PUT'); ?>
                <?php endif; ?>

                <div class="form-grid">
                    <label for="title">Report title
                        <input id="title" name="title" type="text" maxlength="180" value="<?php echo e(old('title', $report->title)); ?>" required>
                    </label>

                    <label for="description">Description
                        <textarea id="description" name="description" maxlength="5000" required><?php echo e(old('description', $report->description)); ?></textarea>
                    </label>

                    <div class="form-row">
                        <label for="category">Category
                            <input id="category" name="category" type="text" maxlength="80" value="<?php echo e(old('category', $report->category)); ?>" placeholder="e.g. Road, drainage, street light" required>
                        </label>
                        <label for="location">Location
                            <input id="location" name="location" type="text" maxlength="255" value="<?php echo e(old('location', $report->location)); ?>" placeholder="Street or community area" required>
                        </label>
                    </div>

                    <?php if($editing): ?>
                        <div class="form-row">
                            <label for="status">Status
                                <select id="status" name="status" required>
                                    <?php $__currentLoopData = ['Pending', 'In Progress', 'Resolved', 'Rejected']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $status): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                        <option value="<?php echo e($status); ?>" <?php if(old('status', $report->status) === $status): echo 'selected'; endif; ?>><?php echo e($status); ?></option>
                                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                                </select>
                            </label>
                            <label for="priority">Priority
                                <select id="priority" name="priority" required>
                                    <?php $__currentLoopData = ['Normal', 'Medium', 'High']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $priority): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                        <option value="<?php echo e($priority); ?>" <?php if(old('priority', $report->priority) === $priority): echo 'selected'; endif; ?>><?php echo e($priority); ?></option>
                                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                                </select>
                            </label>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="actions">
                    <button class="button button-primary" type="submit"><?php echo e($submitLabel); ?></button>
                    <a class="button" href="<?php echo e(route('reports.index')); ?>">Cancel</a>
                </div>
            </form>
        </section>
    </main>
</body>
</html>
<?php /**PATH C:\xampp\htdocs\ResolveHub_Web\ResolveHub_Web_Laravel\resources\views/reports/form.blade.php ENDPATH**/ ?>