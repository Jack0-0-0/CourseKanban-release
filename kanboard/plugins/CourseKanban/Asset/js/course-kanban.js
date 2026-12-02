(function () {
    'use strict';

    var ckMoveQueue = [];
    var ckIsSyncing = false;
    var ckToastTimer = null;

    function isDragSyncBusy() {
        return ckIsSyncing || ckMoveQueue.length > 0;
    }

    // 1. 识别看板三列语义角色（todo / doing / done）
    function normalizeColumnRole(title, index, total) {
        var text = $.trim(String(title || '')).replace(/\s+/g, ' ').toLowerCase();
        if (text === '完成' || text === '已完成' || text === 'done') {
            return 'done';
        }
        if (text === '进行中' || text === '处理中' || text === 'in progress' || text === 'work in progress' || text === 'doing') {
            return 'doing';
        }
        if (text === '待办' || text === '待处理' || text === '准备中' || text === 'backlog' || text === 'ready' || text === 'to do' || text === 'todo') {
            return 'todo';
        }

        if (total >= 3 && index === total - 1) {
            return 'done';
        }
        if (index === 1) {
            return 'doing';
        }
        return 'todo';
    }

    function extractHeaderTitle($th) {
        var $dropdownLink = $th.find('.board-column-expanded .board-column-title > .dropdown > a.dropdown-menu').first();
        if ($dropdownLink.length > 0) {
            return $dropdownLink.clone().children().remove().end().text();
        }
        var $title = $th.find('.board-column-expanded .board-column-title').first();
        if ($title.length > 0) {
            return $title.clone().children().remove().end().text();
        }
        return '';
    }

    function getColumnRoleMap() {
        var map = {};
        var $headers = $('#board tr[class^="board-swimlane-columns-"]').first().find('th.board-column-header[data-column-id]');
        if ($headers.length === 0) {
            $headers = $('th.board-column-header[data-column-id]:not(.board-column-header-first)');
        }
        var total = $headers.length;
        $headers.each(function (idx) {
            var $th = $(this);
            var colId = String($th.attr('data-column-id') || '');
            if (!colId) {
                return;
            }
            var title = extractHeaderTitle($th);
            map[colId] = normalizeColumnRole(title, idx, total);
        });
        return map;
    }

    // 2. 根据列角色实时计算卡片配色与动态截止状态标签（与服务端 CourseTaskHelper 完全同口径）
    function computeDueInfo(dueTs) {
        if (!dueTs || dueTs <= 0) {
            return { state: 'none', cls: '', icon: '', label: '' };
        }
        var now = Math.floor(Date.now() / 1000);
        var diff = dueTs - now;
        if (diff < 0) {
            var overdueDays = Math.max(1, Math.ceil(Math.abs(diff) / 86400));
            return {
                state: 'overdue',
                cls: 'ck-due-overdue',
                icon: 'fa-exclamation-triangle',
                label: '已逾期 ' + overdueDays + ' 天'
            };
        }
        if (diff <= 48 * 3600) {
            var soonLabel;
            if (diff < 3600) {
                soonLabel = '即将逾期（不足1小时）';
            } else if (diff < 86400) {
                soonLabel = '即将逾期（剩 ' + Math.max(1, Math.ceil(diff / 3600)) + ' 小时）';
            } else {
                soonLabel = '剩余 ' + Math.ceil(diff / 86400) + ' 天';
            }
            return {
                state: 'due_soon',
                cls: 'ck-due-soon',
                icon: 'fa-clock-o',
                label: soonLabel
            };
        }
        return {
            state: 'normal',
            cls: 'ck-due-normal',
            icon: 'fa-calendar-o',
            label: '剩余 ' + Math.ceil(diff / 86400) + ' 天'
        };
    }

    function applyCardColumnState($card, role) {
        $card.removeClass('ck-col-todo ck-col-doing ck-col-done ck-task-completed');
        if (role === 'todo' || role === 'doing' || role === 'done') {
            $card.addClass('ck-col-' + role);
        }

        var $row = $card.find('.ck-card-status-row').first();
        if ($row.length === 0) {
            var dueAttr = parseInt($card.attr('data-due-date') || '0', 10) || 0;
            $row = $('<div class="ck-card-status-row" data-ck-state="none" data-due-ts="' + dueAttr + '" style="display:none;"><span class="ck-due-badge"></span></div>');
            var $title = $card.find('.task-board-title').first();
            if ($title.length > 0) {
                $row.insertAfter($title);
            } else {
                $card.append($row);
            }
        }

        var $badge = $row.find('.ck-due-badge');
        var dueTitle = $row.attr('data-due-title') || '';

        if (role === 'done') {
            $card.addClass('ck-task-completed');
            $row.attr('data-ck-state', 'completed').show();
            $badge.attr('class', 'ck-due-badge ck-due-completed')
                .html('<i class="fa fa-check-circle"></i> 已完成');
            return;
        }

        var dueTs = parseInt($row.attr('data-due-ts') || $card.attr('data-due-date') || '0', 10) || 0;
        var info = computeDueInfo(dueTs);
        $row.attr('data-ck-state', info.state);
        if (info.state === 'none') {
            $row.hide();
        } else {
            $badge.attr('class', 'ck-due-badge ' + info.cls)
                .html('<i class="fa ' + info.icon + '"></i> ' + info.label);
            if (dueTitle) {
                $badge.attr('title', dueTitle);
            }
            $row.show();
        }
    }

    // 3. 乐观更新列头与泳道任务计数
    function updateSingleHeaderCount($th, delta) {
        if ($th.length === 0 || delta === 0) {
            return;
        }

        // 折叠态数字
        var $collapsedCount = $th.find('.board-column-collapsed [id^="task-number-column-"]').first();
        if ($collapsedCount.length > 0) {
            var currentCollapsed = parseInt($.trim($collapsedCount.clone().children().remove().end().text()) || '0', 10);
            var nextCollapsed = Math.max(0, (isNaN(currentCollapsed) ? 0 : currentCollapsed) + delta);
            var $acc = $collapsedCount.find('.ui-helper-hidden-accessible').detach();
            $collapsedCount.empty();
            if ($acc.length > 0) {
                $collapsedCount.append($acc);
            }
            $collapsedCount.append(document.createTextNode(String(nextCollapsed)));
        }

        // 展开态列头计数区
        var $countBox = $th.find('.board-column-expanded .board-column-header-task-count').first();
        if ($countBox.length === 0) {
            return;
        }

        var $countSpans = $countBox.children('span').filter(function () {
            var $s = $(this);
            if ($s.hasClass('ck-col-visible-count')) {
                return true;
            }
            var title = ($s.attr('title') || '').toLowerCase();
            if (title.indexOf('score') !== -1 || title.indexOf('分') !== -1 || $s.find('.fa').length > 0) {
                return false;
            }
            return $s.children('span').length > 0;
        });

        if ($countSpans.length === 0 && delta > 0) {
            $countBox.append('<span class="ck-col-visible-count"><span>' + delta + '</span>&nbsp;</span>');
            return;
        }

        $countSpans.each(function () {
            var $outer = $(this);
            var $numHolder = $outer.children('span').first();
            if ($numHolder.length === 0) {
                return;
            }
            var $hidden = $numHolder.find('.ui-helper-hidden-accessible').detach();
            var rawVal = parseInt($.trim($numHolder.text()) || '0', 10);
            var nextVal = Math.max(0, (isNaN(rawVal) ? 0 : rawVal) + delta);
            $numHolder.empty();
            if ($hidden.length > 0) {
                $numHolder.append($hidden);
            }
            $numHolder.append(document.createTextNode(String(nextVal)));
        });
    }

    function applyOptimisticCounts(srcColumnId, srcSwimlaneId, dstColumnId, dstSwimlaneId) {
        if (String(srcColumnId) !== String(dstColumnId)) {
            var $srcTh = $('tr.board-swimlane-columns-' + srcSwimlaneId + ' th.board-column-header-' + srcColumnId);
            var $dstTh = $('tr.board-swimlane-columns-' + dstSwimlaneId + ' th.board-column-header-' + dstColumnId);
            if ($srcTh.length === 0) {
                $srcTh = $('th.board-column-header-' + srcColumnId);
            }
            if ($dstTh.length === 0) {
                $dstTh = $('th.board-column-header-' + dstColumnId);
            }
            updateSingleHeaderCount($srcTh, -1);
            updateSingleHeaderCount($dstTh, 1);
        }
    }

    function reindexColumnPositions($list) {
        $list.children('.task-board').each(function (idx) {
            $(this).attr('data-position', String(idx + 1));
        });
    }

    function getCardPriority($card) {
        var p = parseInt($card.find('.ck-card-status-row').attr('data-priority') || '0', 10);
        if (isNaN(p) || p <= 0) {
            var $badge = $card.find('.ck-priority-badge');
            if ($badge.hasClass('ck-priority-high')) {
                p = 3;
            } else if ($badge.hasClass('ck-priority-medium')) {
                p = 2;
            } else {
                p = 1;
            }
        }
        return p;
    }

    function getCardDueTs($card) {
        var due = parseInt($card.find('.ck-card-status-row').attr('data-due-ts') || $card.attr('data-due-date') || '0', 10);
        return isNaN(due) || due <= 0 ? 0 : due;
    }

    // 按优先级（高->中->低）与临近截止时间（已逾期/最临近在前，无截止时间在后）排序每列卡片
    function sortColumnCards($list) {
        var $cards = $list.children('.task-board');
        if ($cards.length <= 1) {
            return;
        }
        var sorted = $cards.get().sort(function (a, b) {
            var $a = $(a);
            var $b = $(b);
            var pa = getCardPriority($a);
            var pb = getCardPriority($b);
            if (pa !== pb) {
                return pb - pa;
            }
            var da = getCardDueTs($a);
            var db = getCardDueTs($b);
            if (da > 0 && db > 0 && da !== db) {
                return da - db;
            }
            if (da > 0 && db === 0) {
                return -1;
            }
            if (da === 0 && db > 0) {
                return 1;
            }
            var ia = parseInt($a.attr('data-task-id') || '0', 10);
            var ib = parseInt($b.attr('data-task-id') || '0', 10);
            return ia - ib;
        });
        $.each(sorted, function (_, el) {
            $list.append(el);
        });
        reindexColumnPositions($list);
    }

    // 4. 轻量非阻塞同步提示条（替代全屏转圈遮罩）
    function showSyncToast(message, type) {
        var $toast = $('#ck-sync-toast');
        if ($toast.length === 0) {
            $toast = $('<div id="ck-sync-toast" class="ck-sync-toast" role="status" aria-live="polite"></div>').appendTo('body');
        }
        if (ckToastTimer) {
            clearTimeout(ckToastTimer);
            ckToastTimer = null;
        }
        $toast.removeClass('is-success is-error is-visible')
            .addClass(type === 'error' ? 'is-error' : 'is-success')
            .text(message);
        // 触发重排以重播淡入动画
        void $toast[0].offsetWidth;
        $toast.addClass('is-visible');

        ckToastTimer = setTimeout(function () {
            $toast.removeClass('is-visible');
        }, type === 'error' ? 3200 : 1500);
    }

    // 5. 同步全看板三列颜色、快捷筛选高亮、界面冗余入口隐藏
    function syncCourseBoardUI() {
        var roleMap = getColumnRoleMap();

        $.each(roleMap, function (colId, role) {
            var cls = 'ck-col-' + role;
            $('th.board-column-header-' + colId)
                .removeClass('ck-col-todo ck-col-doing ck-col-done')
                .addClass(cls);
            $('td.board-column-' + colId)
                .removeClass('ck-col-todo ck-col-doing ck-col-done')
                .addClass(cls);
        });

        $('.board-task-list').each(function () {
            var $list = $(this);
            var colId = String($list.attr('data-column-id') || '');
            var role = roleMap[colId] || 'todo';
            $list.removeClass('ck-col-todo ck-col-doing ck-col-done').addClass('ck-col-' + role);
            $list.children('.task-board').each(function () {
                applyCardColumnState($(this), role);
            });
            sortColumnCards($list);
        });

        // 若无 .board-task-list 包裹（如公共只读视图兜底）
        $('.task-board').each(function () {
            var $card = $(this);
            if ($card.closest('.board-task-list').length === 0) {
                if ($card.find('[data-ck-state="completed"]').length > 0) {
                    applyCardColumnState($card, 'done');
                }
            }
        });

        var currentSearch = $.trim($('#form-search').val() || '');
        if (currentSearch === '') {
            currentSearch = 'status:open';
        }
        $('.ck-quick-filter-btn').each(function () {
            var btnFilter = $.trim($(this).attr('data-filter') || '');
            $(this).toggleClass('is-active', btnFilter === currentSearch);
        });

        // 兜底隐藏冗余原生入口（兼顾不支持 :has 的环境）
        $('.views-switcher-component .views li').each(function () {
            var $li = $(this);
            if ($li.find('a.view-listing').length > 0 || $li.find('a[href*="Calendar"], a[href*="Gantt"]').length > 0) {
                $li.addClass('ck-hidden-entry');
            }
        });
        $('.project-header .dropdown-component ul li, .filter-box ul li, .menus-container ul li').each(function () {
            var $li = $(this);
            if (
                $li.find('.filter-display-mode, .filter-compact, .filter-vert-collapse').length > 0 ||
                $li.find('a[href*="DocumentationController"], a[href*="FeedController"]').length > 0 ||
                $li.find('a[href*="BoardViewController"][href*="readonly"]').length > 0
            ) {
                $li.addClass('ck-hidden-entry');
            }
        });
    }

    // 6. 接管 Kanboard 原生拖拽：乐观 UI + 顺序后台同步 + 失败精准回滚
    function patchKanboardDragAndPolling() {
        if (typeof Kanboard === 'undefined' || !Kanboard.BoardDragAndDrop) {
            return;
        }

        function rollbackMove(item) {
            var prev = item.prev || {};
            var $task = item.$task;
            if (prev.$parent && prev.$parent.length > 0) {
                if (prev.$next && prev.$next.length > 0 && prev.$next.parent()[0] === prev.$parent[0]) {
                    $task.insertBefore(prev.$next);
                } else {
                    prev.$parent.append($task);
                }
            }

            $task.attr('data-column-id', item.srcColumnId);
            $task.attr('data-swimlane-id', item.srcSwimlaneId);
            $task.attr('data-position', item.srcPosition);

            if (prev.$parent && prev.$parent.length > 0) {
                reindexColumnPositions(prev.$parent);
            }
            if (item.$dstParent && item.$dstParent.length > 0) {
                reindexColumnPositions(item.$dstParent);
            }

            var roleMap = getColumnRoleMap();
            applyCardColumnState($task, roleMap[String(item.srcColumnId)] || 'todo');
            applyOptimisticCounts(item.dstColumnId, item.dstSwimlaneId, item.srcColumnId, item.srcSwimlaneId);
        }

        function processMoveQueue(dndInstance) {
            if (ckIsSyncing || ckMoveQueue.length === 0) {
                if (!ckIsSyncing && ckMoveQueue.length === 0 && dndInstance) {
                    dndInstance.savingInProgress = false;
                }
                return;
            }

            ckIsSyncing = true;
            if (dndInstance) {
                dndInstance.savingInProgress = true;
            }

            var item = ckMoveQueue.shift();
            var fastUrl = $('.ck-quick-filters').attr('data-move-url');
            var saveUrl = fastUrl || $('#board').data('save-url');

            $.ajax({
                cache: false,
                url: saveUrl,
                contentType: 'application/json',
                type: 'POST',
                processData: false,
                data: JSON.stringify({
                    task_id: item.taskId,
                    src_column_id: item.srcColumnId,
                    dst_column_id: item.dstColumnId,
                    swimlane_id: item.swimlaneId,
                    position: item.position
                }),
                success: function (data) {
                    if (data && typeof data === 'object' && data.ok === false) {
                        rollbackMove(item);
                        showSyncToast(data.message || '同步失败，已恢复原位', 'error');
                    } else {
                        if (data && typeof data.unread === 'number') {
                            updateNotifBadge(data.unread);
                        }
                        if (data && data.timestamp) {
                            var checkUrl = $('#board').data('check-url');
                            if (typeof checkUrl === 'string' && checkUrl.indexOf('timestamp=') !== -1) {
                                $('#board').data('check-url', checkUrl.replace(/timestamp=\d+/, 'timestamp=' + data.timestamp));
                            }
                        }
                        if (ckMoveQueue.length === 0) {
                            showSyncToast('✓ 已同步', 'success');
                        }
                    }
                },
                error: function (xhr) {
                    rollbackMove(item);
                    var msg = '网络或权限异常，已恢复原位';
                    if (xhr && xhr.responseJSON && xhr.responseJSON.message) {
                        msg = xhr.responseJSON.message;
                    }
                    showSyncToast(msg, 'error');
                },
                complete: function () {
                    ckIsSyncing = false;
                    processMoveQueue(dndInstance);
                }
            });
        }

        Kanboard.BoardDragAndDrop.prototype.changeTaskState = function () {
            // 取消原生的卡片半透明遮罩与转圈图标
        };

        Kanboard.BoardDragAndDrop.prototype.save = function () {
            // 由乐观拖拽队列接管
        };

        Kanboard.BoardDragAndDrop.prototype.dragAndDrop = function () {
            var self = this;
            var dropzone = $('.board-task-list');
            var params = {
                forcePlaceholderSize: true,
                tolerance: 'pointer',
                connectWith: '.sortable-column:visible',
                placeholder: 'draggable-placeholder',
                items: '.draggable-item',
                start: function (event, ui) {
                    var $item = ui.item;
                    $item.data('ckPrevDragState', {
                        $parent: $item.parent(),
                        $next: $item.next(),
                        columnId: $item.attr('data-column-id'),
                        swimlaneId: $item.attr('data-swimlane-id'),
                        position: $item.attr('data-position')
                    });
                    $item.addClass('draggable-item-selected');
                    ui.placeholder.height($item.outerHeight());
                },
                stop: function (event, ui) {
                    var $task = ui.item;
                    var prev = $task.data('ckPrevDragState') || {};
                    var taskId = $task.attr('data-task-id');
                    var srcColumnId = prev.columnId || $task.attr('data-column-id');
                    var srcSwimlaneId = prev.swimlaneId || $task.attr('data-swimlane-id');
                    var srcPosition = prev.position || $task.attr('data-position');

                    var $dstParent = $task.parent();
                    var dstColumnId = $dstParent.attr('data-column-id');
                    var dstSwimlaneId = $dstParent.attr('data-swimlane-id');
                    var dstPosition = $task.index() + 1;

                    $task.removeClass('draggable-item-selected');

                    if (
                        String(dstColumnId) === String(srcColumnId) &&
                        String(dstSwimlaneId) === String(srcSwimlaneId) &&
                        String(dstPosition) === String(srcPosition)
                    ) {
                        return;
                    }

                    // 0. 权限预校验：观察者禁止移动，普通员工不可移入/移出【完成】列
                    var $toolbar = $('.ck-quick-filters');
                    var canMoveBoard = $toolbar.attr('data-can-move') !== '0';
                    var canManageDone = $toolbar.attr('data-can-manage-done') !== '0';
                    var roleMap = getColumnRoleMap();
                    var srcRole = roleMap[String(srcColumnId)] || 'todo';
                    var dstRole = roleMap[String(dstColumnId)] || 'todo';

                    if (!canMoveBoard || (!canManageDone && (srcRole === 'done' || dstRole === 'done'))) {
                        if (prev.$parent && prev.$parent.length > 0) {
                            if (prev.$next && prev.$next.length > 0 && prev.$next.parent()[0] === prev.$parent[0]) {
                                $task.insertBefore(prev.$next);
                            } else {
                                prev.$parent.append($task);
                            }
                            reindexColumnPositions(prev.$parent);
                        }
                        if ($dstParent && $dstParent.length > 0 && (!prev.$parent || $dstParent[0] !== prev.$parent[0])) {
                            reindexColumnPositions($dstParent);
                        }
                        showSyncToast(
                            !canMoveBoard
                                ? '当前角色仅支持只读查看，无权移动任务'
                                : '仅项目管理员可将任务移入或移出【完成】列',
                            'error'
                        );
                        return;
                    }

                    // 1. 立即切换目标列配色与状态徽章，并按优先级与临近时间重排目标列
                    applyCardColumnState($task, dstRole);

                    $task.attr('data-column-id', dstColumnId);
                    $task.attr('data-swimlane-id', dstSwimlaneId);
                    if (prev.$parent && prev.$parent.length > 0 && prev.$parent[0] !== $dstParent[0]) {
                        reindexColumnPositions(prev.$parent);
                        sortColumnCards($dstParent);
                    } else {
                        reindexColumnPositions($dstParent);
                    }
                    dstPosition = $task.index() + 1;
                    $task.attr('data-position', String(dstPosition));

                    // 2. 立即更新原列与目标列任务数字
                    applyOptimisticCounts(srcColumnId, srcSwimlaneId, dstColumnId, dstSwimlaneId);

                    // 4. 入队后台静默同步
                    ckMoveQueue.push({
                        taskId: taskId,
                        srcColumnId: srcColumnId,
                        srcSwimlaneId: srcSwimlaneId,
                        srcPosition: srcPosition,
                        dstColumnId: dstColumnId,
                        dstSwimlaneId: dstSwimlaneId,
                        swimlaneId: dstSwimlaneId,
                        position: dstPosition,
                        $task: $task,
                        $dstParent: $dstParent,
                        prev: prev
                    });
                    processMoveQueue(self);
                }
            };

            if (typeof isMobile !== 'undefined' && isMobile.any) {
                $('.task-board-sort-handle').css('display', 'inline');
                params.handle = '.task-board-sort-handle';
            }

            dropzone.each(function () {
                $(this).css('min-height', $(this).parent().height());
            });

            dropzone.sortable(params);
        };

        if (Kanboard.BoardPolling) {
            var origCheck = Kanboard.BoardPolling.prototype.check;
            Kanboard.BoardPolling.prototype.check = function () {
                if (isDragSyncBusy()) {
                    return;
                }
                var origShowLoading = this.app.showLoadingIcon;
                this.app.showLoadingIcon = function () {};
                try {
                    origCheck.apply(this, arguments);
                } finally {
                    this.app.showLoadingIcon = origShowLoading;
                }
            };
        }
    }

    patchKanboardDragAndPolling();

    // 7. 高亮评论区 @用户名 提及（仅处理纯文本节点，避免破坏 Markdown HTML）
    function highlightCommentMentions() {
        $('.comment-content .markdown').each(function () {
            var root = this;
            if (root.dataset.ckMentionsDone === '1') {
                return;
            }
            root.dataset.ckMentionsDone = '1';

            var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null, false);
            var textNodes = [];
            var node;
            while ((node = walker.nextNode())) {
                var parentTag = node.parentNode ? node.parentNode.nodeName.toUpperCase() : '';
                if (parentTag === 'CODE' || parentTag === 'PRE' || parentTag === 'A' || parentTag === 'SCRIPT') {
                    continue;
                }
                if (/@([^\s,!:?]+)/.test(node.nodeValue)) {
                    textNodes.push(node);
                }
            }

            textNodes.forEach(function (textNode) {
                var parts = textNode.nodeValue.split(/(@[^\s,!:?]+)/g);
                if (parts.length <= 1) {
                    return;
                }
                var frag = document.createDocumentFragment();
                parts.forEach(function (part) {
                    if (/^@[^\s,!:?]+$/.test(part)) {
                        var span = document.createElement('span');
                        span.className = 'ck-mention';
                        span.textContent = part;
                        frag.appendChild(span);
                    } else if (part !== '') {
                        frag.appendChild(document.createTextNode(part));
                    }
                });
                textNode.parentNode.replaceChild(frag, textNode);
            });
        });
    }

    // 8. 顶部站内通知中心交互 + 页面加载后延迟 1.5s 异步触发懒扫描
    function updateNotifBadge(count) {
        var $badge = $('.ck-notif-badge');
        var $bell = $('.ck-notif-bell');
        var $icon = $bell.find('i.fa-bell');

        if (count > 0) {
            $badge.text(count > 99 ? '99+' : count).show();
            $bell.addClass('has-unread');
            $icon.addClass('web-notification-icon');
        } else {
            $badge.text('0').hide();
            $bell.removeClass('has-unread');
            $icon.removeClass('web-notification-icon');
        }
    }

    function scheduleDeferredLazySync(delayMs) {
        var $wrapper = $('.ck-notif-wrapper');
        var syncUrl = $wrapper.attr('data-lazy-sync-url');
        if (!syncUrl) {
            return;
        }

        setTimeout(function () {
            if (isDragSyncBusy()) {
                scheduleDeferredLazySync(1000);
                return;
            }
            $.getJSON(syncUrl, function (res) {
                if (res && typeof res.unread === 'number') {
                    updateNotifBadge(res.unread);
                }
            });
        }, delayMs);
    }

    function loadNotificationDropdown(url) {
        var $wrapper = $('.ck-notif-wrapper');
        var $panel = $wrapper.find('.ck-notif-panel');
        $panel.html('<div class="ck-notif-loading">正在加载通知...</div>').show();

        $.get(url, function (html) {
            $panel.html(html);
            var unread = parseInt($panel.find('.ck-notif-list').attr('data-unread-count') || '0', 10);
            updateNotifBadge(isNaN(unread) ? 0 : unread);
        }).fail(function () {
            $panel.html('<div class="ck-notif-empty">加载通知失败，请刷新重试。</div>');
        });
    }

    $(document).on('click', '.ck-notif-bell', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $wrapper = $(this).closest('.ck-notif-wrapper');
        var $panel = $wrapper.find('.ck-notif-panel');

        if ($panel.is(':visible')) {
            $panel.hide();
        } else {
            loadNotificationDropdown($wrapper.data('dropdown-url'));
        }
    });

    $(document).on('click', '.js-ck-check-deadlines', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $wrapper = $(this).closest('.ck-notif-wrapper');
        loadNotificationDropdown($wrapper.data('check-now-url'));
    });

    $(document).on('click', '.js-ck-mark-all-read', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $wrapper = $(this).closest('.ck-notif-wrapper');
        $.getJSON($wrapper.data('mark-all-url'), function (res) {
            updateNotifBadge(res && typeof res.unread === 'number' ? res.unread : 0);
            loadNotificationDropdown($wrapper.data('dropdown-url'));
        });
    });

    $(document).on('click', '.ck-notif-panel-footer a', function () {
        $('.ck-notif-panel').hide();
    });

    $(document).on('click', function (e) {
        if ($(e.target).closest('.ck-notif-wrapper').length === 0) {
            $('.ck-notif-panel').hide();
        }
    });

    // 展开高级选项时确保 Select2 控件宽度自适应（details toggle 不冒泡，需用捕获阶段监听）
    document.addEventListener('toggle', function (e) {
        if (e.target && e.target.classList && e.target.classList.contains('ck-advanced-options') && e.target.open) {
            $(e.target).find('.select2-container').css('width', '100%');
        }
    }, true);

    // 8.5 优化日期/时间选择器底部按钮：将原“关闭”拆分为明确的“取消”（恢复原值）与“确定”（确认并关闭）
    var ckActiveDateInput = null;

    function enhanceDatePickerButtons() {
        var $dp = $('#ui-datepicker-div');
        var $pane = $dp.find('.ui-datepicker-buttonpane');
        if ($pane.length === 0) {
            return;
        }
        var $closeBtn = $pane.find('button.ui-datepicker-close');
        if ($closeBtn.length > 0) {
            $closeBtn.text('确定');
            if ($pane.find('.ck-dp-cancel').length === 0) {
                $('<button type="button" class="ui-state-default ui-priority-secondary ui-corner-all ck-dp-cancel">取消</button>')
                    .insertBefore($closeBtn);
            }
        }
        $pane.find('button.ui-datepicker-current').removeClass('ui-priority-secondary');
    }

    function configureDatePickerDefaults() {
        if (typeof $ === 'undefined' || !$.datepicker) {
            return;
        }
        if ($.datepicker.regional && $.datepicker.regional['zh-CN']) {
            $.datepicker.regional['zh-CN'].closeText = '确定';
        }
        if ($.timepicker && $.timepicker.regional && $.timepicker.regional['zh-CN']) {
            $.timepicker.regional['zh-CN'].closeText = '确定';
            $.timepicker.regional['zh-CN'].currentText = '现在时间';
        }
        $('.form-date, .form-datetime').each(function () {
            var $el = $(this);
            if ($el.hasClass('hasDatepicker')) {
                $el.datepicker('option', 'closeText', '确定');
            }
        });
    }

    $(document).on('focusin mousedown', '.form-date, .form-datetime', function () {
        var $input = $(this);
        ckActiveDateInput = $input;
        if (!$('#ui-datepicker-div').is(':visible')) {
            $input.attr('data-ck-orig-val', $input.val() || '');
        }
        setTimeout(enhanceDatePickerButtons, 10);
    });

    $(document).on('click', '#ui-datepicker-div .ck-dp-cancel', function (e) {
        e.preventDefault();
        e.stopPropagation();
        if (ckActiveDateInput && ckActiveDateInput.length > 0) {
            var origVal = ckActiveDateInput.attr('data-ck-orig-val');
            if (typeof origVal === 'string') {
                ckActiveDateInput.val(origVal);
            }
        }
        if ($.datepicker && typeof $.datepicker._hideDatepicker === 'function') {
            $.datepicker._hideDatepicker();
        }
    });

    if (typeof MutationObserver !== 'undefined') {
        $(document).ready(function () {
            var dpEl = document.getElementById('ui-datepicker-div');
            if (dpEl) {
                var observer = new MutationObserver(function () {
                    enhanceDatePickerButtons();
                });
                observer.observe(dpEl, { childList: true, subtree: true });
            }
        });
    }

    if (typeof KB !== 'undefined' && typeof KB.on === 'function') {
        KB.on('modal.afterRender', function () {
            configureDatePickerDefaults();
        });
    }

    $(document).ready(function () {
        configureDatePickerDefaults();
        syncCourseBoardUI();
        highlightCommentMentions();
        scheduleDeferredLazySync(1500);
    });

    $(document).ajaxComplete(function (event, xhr, settings) {
        // 拖拽静默同步期间不重复全盘重扫无关 DOM
        if (settings && settings.url && settings.url.indexOf('CourseBoardController') !== -1) {
            return;
        }
        syncCourseBoardUI();
        highlightCommentMentions();
    });

    // 9. 注册双口径燃尽图前端组件（含理想参考虚线）
    if (typeof KB !== 'undefined' && typeof KB.component === 'function') {
        KB.component('course-project-burndown', function (containerElement, options) {
            this.render = function () {
                var categories = options.categories || [];
                var actualData = ['actual'].concat(options.actualSeries || []);
                var idealData = ['ideal'].concat(options.idealSeries || []);

                var chartDiv = document.createElement('div');
                chartDiv.id = 'ck-burndown-chart';
                containerElement.appendChild(chartDiv);

                var names = {};
                names['actual'] = options.labelActual || '实际剩余工作量';
                names['ideal'] = options.labelIdeal || '理想燃尽参考线';

                c3.generate({
                    bindto: chartDiv,
                    data: {
                        columns: [actualData, idealData],
                        names: names,
                        colors: {
                            actual: '#1d4ed8',
                            ideal: '#ef4444'
                        },
                        classes: {
                            ideal: 'ideal'
                        },
                        types: {
                            actual: 'area',
                            ideal: 'line'
                        }
                    },
                    point: {
                        r: 3.5
                    },
                    axis: {
                        x: {
                            type: 'category',
                            categories: categories,
                            tick: {
                                rotate: categories.length > 10 ? 30 : 0,
                                multiline: false
                            }
                        },
                        y: {
                            min: 0,
                            padding: { bottom: 0 }
                        }
                    },
                    grid: {
                        y: { show: true }
                    }
                });
            };
        });
    }
})();
