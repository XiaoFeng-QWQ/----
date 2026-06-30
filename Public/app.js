(() => {
    $(document).ready(() => {
        const $canvas = $('#gameCanvas');
        const canvas = $canvas[0];
        const ctx = canvas.getContext('2d', { alpha: false });
        const $connectionStatus = $('#connectionStatus');
        const $messages = $('#messages');
        const $roomInfo = $('#roomInfo');
        const $authOverlay = $('#authOverlay');
        const $nativePicker = $('#nativeColorPicker');
        const $lineWidth = $('#lineWidth');
        const $toolbar = $('#mainToolbar');

        const $roomListPanel = $('#roomListPanel');
        const $roomListContainer = $('#roomListContainer');
        const $htmlCreateBtn = $('#htmlCreateRoomBtn');

        const $loginCard = $('#loginCard');
        const $registerCard = $('#registerCard');
        const $loginUsername = $('#loginUsername');
        const $loginPassword = $('#loginPassword');
        const $regUsername = $('#regUsername');
        const $regNickname = $('#regNickname');
        const $regPassword = $('#regPassword');
        const $regConfirm = $('#regConfirmPassword');

        const $statusBar = $('.status-bar');
        const $statusLeft = $statusBar.children().first();
        const $statusControls = $('<div class="status-controls"></div>');
        const $startGameBtn = $('<button class="action-btn" id="startGameBtn">开始</button>');
        const $leaveRoomBtn = $('<button class="action-btn secondary" id="leaveRoomBtn">离开</button>');
        const $clearCanvasBtn = $('<button class="action-btn secondary" id="clearCanvasBtn">清空</button>');
        const $adminToggleBtn = $('<button class="action-btn secondary hidden" id="adminToggleBtn">管理</button>');
        $statusControls.append($startGameBtn, $leaveRoomBtn, $clearCanvasBtn, $adminToggleBtn);
        $connectionStatus.before($statusControls);

        const $phaseInfo = $('<span id="phaseInfo" class="status-chip">阶段: -</span>');
        const $timerInfo = $('<span id="timerInfo" class="status-chip">剩余: --</span>');
        const $roleInfo = $('<span id="roleInfo" class="status-chip">角色: -</span>');
        const $wordInfo = $('<span id="wordInfo" class="status-chip word-info hidden"></span>');
        $statusLeft.append($phaseInfo, $timerInfo, $roleInfo, $wordInfo);

        const $playerChip = $(
            '<span id="playerChip" class="player-chip">' +
            '<span id="playerName">未登录</span>' +
            '<button id="profileBtn">信息</button>' +
            '<button id="logoutBtn" class="secondary">退出</button>' +
            '</span>'
        );
        $statusLeft.append($playerChip);

        const $adminPanel = $(
            '<div id="adminPanel" class="admin-panel hidden">' +
            '<div class="admin-header">' +
            '<strong>管理员面板</strong>' +
            '<span class="admin-badge">Online</span>' +
            '</div>' +
            '<div class="admin-actions">' +
            '<input id="adminCommandInput" placeholder="命令: rooms | kick fd=12 | broadcast message=hello" />' +
            '<button id="adminSendBtn">发送</button>' +
            '<div class="admin-quick">' +
            '<button data-cmd="status">状态</button>' +
            '<button data-cmd="rooms">房间</button>' +
            '<button data-cmd="players">玩家</button>' +
            '<button data-cmd="broadcast">广播</button>' +
            '</div>' +
            '</div>' +
            '<div class="admin-tabs">' +
            '<button class="active" data-tab="overview">概览</button>' +
            '<button data-tab="rooms">房间</button>' +
            '<button data-tab="players">玩家</button>' +
            '<button data-tab="logs">日志</button>' +
            '</div>' +
            '<div class="admin-body">' +
            '<div class="admin-tab active" data-tab="overview">' +
            '<div class="admin-section-title">服务器状态</div>' +
            '<div id="adminStatusBox" class="admin-kv"></div>' +
            '<div class="admin-hint" id="adminStatusHint">点击上方“状态”获取最新信息。</div>' +
            '</div>' +
            '<div class="admin-tab" data-tab="rooms">' +
            '<div class="admin-section-title">房间列表</div>' +
            '<div id="adminRoomsBox"></div>' +
            '</div>' +
            '<div class="admin-tab" data-tab="players">' +
            '<div class="admin-section-title">在线玩家</div>' +
            '<div id="adminPlayersBox"></div>' +
            '</div>' +
            '<div class="admin-tab" data-tab="logs">' +
            '<div class="admin-section-title">操作日志</div>' +
            '<div id="adminLogsBox" class="admin-hint">命令执行结果会展示在这里。</div>' +
            '</div>' +
            '</div>' +
            '</div>'
        );
        $('.chat-area').prepend($adminPanel);
        const $adminTabs = $adminPanel.find('.admin-tabs button');
        const $adminStatusBox = $adminPanel.find('#adminStatusBox');
        const $adminStatusHint = $adminPanel.find('#adminStatusHint');
        const $adminRoomsBox = $adminPanel.find('#adminRoomsBox');
        const $adminPlayersBox = $adminPanel.find('#adminPlayersBox');
        const $adminLogsBox = $adminPanel.find('#adminLogsBox');

        const $judgeOverlay = $(
            '<div id="judgeOverlay" class="judge-overlay hidden">' +
            '<div class="judge-card">' +
            '<div><strong>请选择猜对的玩家</strong></div>' +
            '<div id="judgeList" class="judge-list"></div>' +
            '<button id="judgeCancel" class="action-btn secondary" style="margin-top:10px;">取消</button>' +
            '</div>' +
            '</div>'
        ).appendTo('body');
        const $judgeList = $judgeOverlay.find('#judgeList');

        const $profileModal = $(
            '<div id="profileModal" class="profile-modal hidden">' +
            '<div class="profile-card">' +
            '<h3>玩家信息</h3>' +
            '<div id="profileContent" class="profile-kv"></div>' +
            '<div class="profile-actions"><button id="profileClose">关闭</button></div>' +
            '</div>' +
            '</div>'
        ).appendTo('body');
        const $profileContent = $profileModal.find('#profileContent');

        const $importInput = $('<input type="file" id="importInput" accept="image/*" style="display:none" />');
        $('body').append($importInput);

        const currentConfig = {
            color: '#000000',
            width: 3,
            tool: 'brush',
        };

        let zoom = 1.0;
        let roomList = [];
        let currentRoomId = null;
        let currentRoomInfo = null;
        let userToken = localStorage.getItem('userToken') || '';
        let ws = null;
        let isDrawing = false;
        let lastPoint = null;
        let drawQueue = [];
        let savedImageData = null;
        let remoteStates = {};

        let pingInterval = null;
        let pingStartTime = 0;
        let currentPing = 0;
        let lastPongTime = Date.now();

        let myFd = null;
        let isAdmin = false;
        let currentPhase = 'waiting';
        let currentPainterFd = null;
        let currentWord = '';
        let currentHint = '';
        let phaseEndAt = 0;
        let currentUser = null;

        const SEND_INTERVAL = 40;
        const MIN_DISTANCE = 4;

        const clearInputErrors = () => {
            $('.error-message').text('').hide();
            $('input').removeClass('error');
        };

        const showFieldError = (fieldId, msg) => {
            $(`#${fieldId}`).addClass('error');
            $(`#${fieldId}Error`).text(msg).show();
        };

        const addLog = (name, text, cls = 'msg-usr') => {
            $messages.append(`<div class="${cls}"><strong>${name}:</strong> ${text}</div>`);
            $messages.scrollTop($messages[0].scrollHeight);
        };

        const adminState = {
            status: null,
            rooms: [],
            players: [],
            logs: []
        };

        const pushAdminLog = (message, tone = 'info') => {
            const ts = new Date().toLocaleTimeString();
            adminState.logs.unshift({ ts, message, tone });
            adminState.logs = adminState.logs.slice(0, 20);
            const html = adminState.logs.map((item) => {
                const color = item.tone === 'error' ? '#c0392b' : item.tone === 'success' ? '#2c7a2c' : '#444';
                return `<div style="margin-bottom:4px;color:${color};"><strong>[${item.ts}]</strong> ${item.message}</div>`;
            }).join('');
            $adminLogsBox.html(html || '<div class="admin-empty">暂无日志</div>');
        };

        const renderAdminStatus = (data) => {
            adminState.status = data || null;
            if (!data) {
                $adminStatusBox.html('<div class="admin-empty">暂无状态信息</div>');
                $adminStatusHint.show();
                return;
            }
            $adminStatusHint.hide();
            const rows = Object.entries(data).map(([k, v]) => {
                return `<div>${k}</div><div>${v}</div>`;
            }).join('');
            $adminStatusBox.html(rows || '<div class="admin-empty">暂无状态信息</div>');
        };

        const renderAdminRooms = (rooms) => {
            adminState.rooms = Array.isArray(rooms) ? rooms : [];
            if (!adminState.rooms.length) {
                $adminRoomsBox.html('<div class="admin-empty">当前没有房间</div>');
                return;
            }
            const rows = adminState.rooms.map((room) => {
                const phase = room.phase_name || room.phase || '-';
                const owner = room.owner_nickname || room.owner_fd || '-';
                return `
                    <tr>
                        <td>${room.room_id || '-'}</td>
                        <td>${phase}</td>
                        <td>${room.player_count || 0}</td>
                        <td>${owner}</td>
                        <td>${room.round || 0}/${room.max_rounds || 0}</td>
                        <td>${room.time_remaining || 0}s</td>
                        <td class="actions">
                            <button class="primary" data-admin-action="room" data-room-id="${room.room_id}">详情</button>
                            <button data-admin-action="force_start" data-room-id="${room.room_id}">开始</button>
                            <button data-admin-action="force_end" data-room-id="${room.room_id}">结束</button>
                            <button data-admin-action="clear_canvas" data-room-id="${room.room_id}">清屏</button>
                        </td>
                    </tr>
                `;
            }).join('');
            $adminRoomsBox.html(`
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>房间</th>
                            <th>阶段</th>
                            <th>人数</th>
                            <th>房主</th>
                            <th>回合</th>
                            <th>剩余</th>
                            <th>操作</th>
                        </tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>
            `);
        };

        const renderAdminPlayers = (players) => {
            adminState.players = Array.isArray(players) ? players : [];
            if (!adminState.players.length) {
                $adminPlayersBox.html('<div class="admin-empty">暂无在线玩家</div>');
                return;
            }
            const rows = adminState.players.map((p) => {
                const name = p.name || p.nickname || p.username || `玩家${p.fd}`;
                const muted = p.muted ? '是' : '否';
                return `
                    <tr>
                        <td>${p.fd || '-'}</td>
                        <td>${p.user_id || '-'}</td>
                        <td>${name}</td>
                        <td>${p.room_id || '-'}</td>
                        <td>${p.score || 0}</td>
                        <td>${p.is_painter ? '是' : '否'}</td>
                        <td>${muted}</td>
                        <td class="actions">
                            <button class="primary" data-admin-action="kick" data-fd="${p.fd}">踢出</button>
                            <button data-admin-action="mute" data-fd="${p.fd}">禁言</button>
                            <button data-admin-action="unmute" data-fd="${p.fd}">解禁</button>
                            <button data-admin-action="ban" data-user-id="${p.user_id || ''}">封禁</button>
                        </td>
                    </tr>
                `;
            }).join('');
            $adminPlayersBox.html(`
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>FD</th>
                            <th>UID</th>
                            <th>昵称</th>
                            <th>房间</th>
                            <th>积分</th>
                            <th>画家</th>
                            <th>禁言</th>
                            <th>操作</th>
                        </tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>
                <div class="admin-hint">提示: 封禁会对用户 ID 生效，可在命令里添加 minutes=30。</div>
            `);
        };

        const sendAdminCommand = (command) => {
            if (!command) return;
            if (!ws || ws.readyState !== WebSocket.OPEN) {
                pushAdminLog('WebSocket未连接，无法发送命令', 'error');
                return;
            }
            ws.send(JSON.stringify({ action: 'admin', command }));
            pushAdminLog(`发送命令: ${command}`, 'info');
        };

        const refreshAdminPanels = () => {
            if (!isAdmin) return;
            sendAdminCommand('status');
            sendAdminCommand('rooms');
            sendAdminCommand('players');
        };

        const updateSavedImageData = () => {
            if (canvas.width > 0 && canvas.height > 0) {
                savedImageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
            }
        };

        const setTool = (tool) => {
            currentConfig.tool = tool;
            $('.tool-btn').removeClass('active');
            $(`.tool-btn[data-tool="${tool}"]`).addClass('active');
        };

        const setColor = (color, $btn) => {
            setTool('brush');
            currentConfig.color = color;
            $nativePicker.val(color);
            $('.color-btn').removeClass('active');
            $btn.addClass('active');
        };

        const clearCanvas = () => {
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            updateSavedImageData();
        };

        const applyImportImage = (filePath) => {
            if (!filePath) return;
            const img = new Image();
            img.onload = () => {
                clearCanvas();
                const ratio = Math.min(canvas.width / img.width, canvas.height / img.height);
                const w = img.width * ratio;
                const h = img.height * ratio;
                const x = (canvas.width - w) / 2;
                const y = (canvas.height - h) / 2;
                ctx.drawImage(img, x, y, w, h);
                updateSavedImageData();
            };
            img.src = filePath;
        };

        const updateConnectionDisplay = () => {
            if (ws && ws.readyState === WebSocket.OPEN) {
                const timeSinceLastPong = Date.now() - lastPongTime;
                if (timeSinceLastPong > 10000) {
                    $connectionStatus.removeClass('connected').addClass('disconnected').text(`延迟: ${currentPing}ms ⚠️`);
                } else {
                    $connectionStatus.removeClass('disconnected').addClass('connected').text(`延迟: ${currentPing}ms`);
                }
            } else {
                $connectionStatus.removeClass('connected').addClass('disconnected').text('未连接');
            }
        };

        const sendPing = () => {
            if (ws && ws.readyState === WebSocket.OPEN) {
                pingStartTime = Date.now();
                ws.send(JSON.stringify({
                    action: 'ping',
                    time: pingStartTime,
                }));
            }
        };

        const startPingInterval = () => {
            if (pingInterval) clearInterval(pingInterval);
            pingInterval = setInterval(() => {
                sendPing();
                if (Date.now() - lastPongTime > 15000) {
                    addLog('系统', '连接超时，正在重连...', 'msg-err');
                    if (ws) ws.close();
                    connectWs('', '', false);
                }
                updateConnectionDisplay();
            }, 3000);
        };

        const canDraw = () => {
            return currentRoomId && currentPhase === 'painting' && currentPainterFd === myFd;
        };

        const updateToolbarState = () => {
            $toolbar.toggleClass('disabled-toolbar', !canDraw());
        };

        const updateStatusBar = () => {
            const phaseMap = {
                waiting: '等待',
                picking: '选画师',
                painting: '绘画中',
                guessing: '猜测中',
                judging: '判决中',
                round_end: '回合结束',
                post_game: '结算中'
            };
            const phaseText = phaseMap[currentPhase] || currentPhase || '-';
            $phaseInfo.text(`阶段: ${phaseText}`);
            const roleText = currentRoomId ? (currentPainterFd === myFd ? '画师' : '猜测者') : '-';
            $roleInfo.text(`角色: ${roleText}`);
            if (currentPainterFd === myFd && currentWord) {
                $wordInfo.text(`题目: ${currentWord}`).removeClass('hidden');
            } else if (currentHint) {
                $wordInfo.text(`提示: ${currentHint}`).removeClass('hidden');
            } else {
                $wordInfo.addClass('hidden');
            }
            const isOwner = currentRoomInfo && currentRoomInfo.owner_fd === myFd;
            $startGameBtn.toggleClass('hidden', !(isOwner && currentPhase === 'waiting'));
            $leaveRoomBtn.toggleClass('hidden', !currentRoomId);
            $clearCanvasBtn.toggleClass('hidden', !currentRoomId);
            updateToolbarState();
        };

        const updatePlayerChip = () => {
            if (!currentUser) {
                $playerChip.addClass('hidden');
                $('#playerName').text('未登录');
                return;
            }
            const name = currentUser.nickname || currentUser.username || '玩家';
            $('#playerName').text(name);
            $playerChip.removeClass('hidden');
        };

        const showProfileModal = (profile) => {
            if (!profile) return;
            const rows = [
                ['用户名', profile.username || '-'],
                ['昵称', profile.nickname || '-'],
                ['加入时间', profile.join_date || '-'],
                ['总局数', profile.games_played ?? '-'],
                ['胜场', profile.games_won ?? '-'],
                ['胜率', profile.win_rate != null ? profile.win_rate + '%' : '-'],
                ['最佳分', profile.best_score ?? '-'],
                ['平均分', profile.average_score ?? '-'],
                ['总分', profile.total_score ?? '-']
            ];
            $profileContent.html(rows.map(r => `<div>${r[0]}</div><div>${r[1]}</div>`).join(''));
            $profileModal.removeClass('hidden');
        };

        const updateRoomState = (roomInfo) => {
            currentRoomInfo = roomInfo || null;
            if (roomInfo) {
                currentPhase = roomInfo.phase || currentPhase;
                currentPainterFd = roomInfo.current_painter ? roomInfo.current_painter.fd : null;
                if (roomInfo.time_limit) {
                    phaseEndAt = Date.now() + roomInfo.time_limit * 1000;
                }
                currentHint = roomInfo.word_hint || currentHint;
            }
            updateStatusBar();
        };

        const renderRoomList = () => {
            if (!roomList || roomList.length === 0) {
                $roomListContainer.html('<div class="empty-rooms">暂无房间，点击上方按钮创建</div>');
                return;
            }
            let htmlStr = '';
            roomList.forEach((room) => {
                const roomId = room.room_id || '????';
                const owner = room.owner_nickname || '房主';
                const count = room.player_count || 0;
                const playing = room.phase && room.phase !== 'waiting';
                const status = playing ? 'playing' : '';
                const statusText = playing ? '⚔️进行中' : '⏳等待';
                htmlStr += `
                    <div class="room-item" data-room-id="${roomId}">
                        <div class="room-info">
                            <span class="room-status ${status}">${statusText}</span>
                            <div class="room-detail">
                                <span class="room-id">${roomId.substring(0, 10)}</span>
                                <span class="room-owner">👤 ${owner}</span>
                            </div>
                        </div>
                        <span class="room-count">${count} 人</span>
                    </div>
                `;
            });
            $roomListContainer.html(htmlStr);
        };

        const handleRemoteDraw = (senderId, batch) => {
            const ensureState = (fd) => {
                if (!remoteStates[fd]) {
                    remoteStates[fd] = { x: 0, y: 0, c: '#000', w: 3, tool: 'brush', sw: 0, sh: 0 };
                }
                return remoteStates[fd];
            };
            const isTypeValue = (v) => [0, 1, 2, 3, 4, 5].includes(v);
            const getScale = (st) => {
                if (!st.sw || !st.sh) return { sx: 1, sy: 1, s: 1 };
                const sx = canvas.width / st.sw;
                const sy = canvas.height / st.sh;
                return { sx, sy, s: (sx + sy) / 2 };
            };

            batch.forEach((op) => {
                if (!Array.isArray(op) || op.length === 0) return;
                let localFd = senderId || 0;
                let type = op[0];
                let args = op.slice(1);

                if (!isTypeValue(type) && op.length >= 2 && isTypeValue(op[1])) {
                    localFd = op[0];
                    type = op[1];
                    args = op.slice(2);
                }

                const st = ensureState(localFd);
                const scale = getScale(st);
                switch (type) {
                    case 5: {
                        const [sw, sh] = args;
                        st.sw = sw;
                        st.sh = sh;
                        break;
                    }
                    case 1: {
                        const [x, y, c, w, tool] = args;
                        st.x = x * scale.sx;
                        st.y = y * scale.sy;
                        st.c = c;
                        st.w = w * scale.s;
                        st.tool = tool;
                        ctx.fillStyle = st.c;
                        ctx.beginPath();
                        ctx.arc(st.x, st.y, st.w / 2, 0, 2 * Math.PI);
                        ctx.fill();
                        break;
                    }
                    case 2: {
                        const [x, y] = args;
                        const nx = x * scale.sx;
                        const ny = y * scale.sy;
                        ctx.strokeStyle = st.c;
                        ctx.lineWidth = st.w;
                        ctx.beginPath();
                        ctx.moveTo(st.x, st.y);
                        ctx.lineTo(nx, ny);
                        ctx.stroke();
                        st.x = nx; st.y = ny;
                        break;
                    }
                    case 4: {
                        const [x1, y1, x2, y2, tool, color, width] = args;
                        const nx1 = x1 * scale.sx;
                        const ny1 = y1 * scale.sy;
                        const nx2 = x2 * scale.sx;
                        const ny2 = y2 * scale.sy;
                        ctx.strokeStyle = color;
                        ctx.lineWidth = width * scale.s;
                        if (tool === 'line') {
                            ctx.beginPath();
                            ctx.moveTo(nx1, ny1);
                            ctx.lineTo(nx2, ny2);
                            ctx.stroke();
                        } else if (tool === 'rect') {
                            ctx.strokeRect(Math.min(nx1, nx2), Math.min(ny1, ny2), Math.abs(nx2 - nx1), Math.abs(ny2 - ny1));
                        } else if (tool === 'ellipse') {
                            ctx.beginPath();
                            ctx.ellipse((nx1 + nx2) / 2, (ny1 + ny2) / 2, Math.abs(nx2 - nx1) / 2, Math.abs(ny2 - ny1) / 2, 0, 0, 2 * Math.PI);
                            ctx.stroke();
                        }
                        break;
                    }
                    case 3: {
                        const [x, y, text, color, fontSize] = args;
                        const nx = x * scale.sx;
                        const ny = y * scale.sy;
                        ctx.font = `bold ${fontSize * 4 * scale.s}px Menlo`;
                        ctx.fillStyle = color;
                        ctx.fillText(text, nx, ny);
                        break;
                    }
                }
            });
            updateSavedImageData();
        };

        const resizeCanvas = (restore = true) => {
            if (restore && canvas.width > 0) {
                try {
                    savedImageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
                } catch {
                    savedImageData = null;
                }
            }
            const rect = canvas.parentElement.getBoundingClientRect();
            canvas.width = rect.width || 600;
            canvas.height = rect.height + 30 || 400;
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            if (savedImageData) {
                ctx.putImageData(savedImageData, 0, 0);
            }
        };

        setInterval(() => {
            if (phaseEndAt > 0) {
                const remaining = Math.max(0, Math.ceil((phaseEndAt - Date.now()) / 1000));
                $timerInfo.text(`剩余: ${remaining}s`);
            } else {
                $timerInfo.text('剩余: --');
            }
        }, 500);

        const handleWsMessage = (evt) => {
            const raw = evt.data;
            if (typeof raw !== 'string' || raw.trim().charAt(0) !== '{') {
                return;
            }
            let msg;
            try {
                msg = JSON.parse(raw);
            } catch (err) {
                return;
            }

            if (msg.type === 'pong') {
                if (pingStartTime > 0) {
                    currentPing = Date.now() - pingStartTime;
                    lastPongTime = Date.now();
                    updateConnectionDisplay();
                }
                return;
            }

            switch (msg.type) {
                case 'bootstrap':
                    myFd = msg.fd;
                    isAdmin = !!msg.is_admin;
                    currentUser = msg.user || currentUser;
                    updatePlayerChip();
                    if (isAdmin) {
                        $adminToggleBtn.removeClass('hidden');
                        $adminPanel.removeClass('hidden');
                        refreshAdminPanels();
                    }
                    break;
                case 'draw_batch':
                    handleRemoteDraw(msg.fd || 0, msg.data || []);
                    break;
                case 'draw_history':
                    handleRemoteDraw(msg.fd || 0, msg.data || []);
                    break;
                case 'clear_canvas':
                    clearCanvas();
                    break;
                case 'import_image':
                    applyImportImage(msg.file_path);
                    break;
                case 'room_list':
                    roomList = msg.rooms || [];
                    renderRoomList();
                    addLog('系统', `房间列表更新 (${roomList.length}间)`, 'msg-sys');
                    break;
                case 'chat':
                    addLog(msg.player_name, msg.message);
                    break;
                case 'player_joined':
                case 'player_left': {
                    const roomId = msg.room_id || currentRoomId;
                    if (msg.room_info) {
                        $roomInfo.text(` | 房间: ${roomId} (${msg.room_info.player_count}人) | ${msg.room_info.phase_name || ''}`);
                        updateRoomState(msg.room_info);
                    } else if (msg.player_count) {
                        const currentText = $roomInfo.text();
                        $roomInfo.text(currentText.replace(/\d+人/, msg.player_count + '人'));
                    }
                    break;
                }
                case 'login_success':
                    if (msg.token) {
                        userToken = msg.token;
                        localStorage.setItem('userToken', userToken);
                    }
                    currentUser = msg.user || currentUser;
                    updatePlayerChip();
                    if (msg.is_admin) {
                        isAdmin = true;
                        $adminToggleBtn.removeClass('hidden');
                        $adminPanel.removeClass('hidden');
                        refreshAdminPanels();
                    }
                    addLog('系统', msg.message, 'msg-sys');
                    $authOverlay.addClass('hidden');
                    clearInputErrors();
                    break;
                case 'register_success':
                    addLog('系统', msg.message, 'msg-sys');
                    $registerCard.addClass('hidden');
                    $loginCard.removeClass('hidden');
                    $regUsername.val(''); $regNickname.val(''); $regPassword.val(''); $regConfirm.val('');
                    clearInputErrors();
                    break;
                case 'profile':
                    showProfileModal(msg.profile);
                    break;
                case 'logout_success':
                    currentUser = null;
                    userToken = '';
                    localStorage.removeItem('userToken');
                    updatePlayerChip();
                    addLog('系统', msg.message || '已退出登录', 'msg-sys');
                    break;
                case 'error':
                    addLog('系统', msg.message, 'msg-err');
                    if (msg.action === 'reg') {
                        $registerCard.removeClass('hidden'); $loginCard.addClass('hidden');
                        showFieldError('regConfirm', msg.message || '注册失败');
                    } else if (msg.action === 'login') {
                        $loginCard.removeClass('hidden'); $registerCard.addClass('hidden');
                        showFieldError('loginPassword', msg.message || '登录失败');
                    }
                    $authOverlay.removeClass('hidden');
                    break;
                case 'painter_word':
                    currentWord = msg.word || '';
                    currentHint = msg.word_data?.hint || '';
                    updateStatusBar();
                    if (currentPainterFd === myFd) {
                        addLog('系统', `你的题目: ${currentWord}`, 'msg-sys');
                    }
                    break;
                case 'painter_judge':
                    if (currentPainterFd === myFd) {
                        $judgeList.empty();
                        (msg.guessers || []).forEach((g) => {
                            const $btn = $(`<button>${g.name}</button>`);
                            $btn.on('click', () => {
                                ws?.send(JSON.stringify({ action: 'painter_judge', selected_fd: g.fd, room_id: currentRoomId }));
                                $judgeOverlay.addClass('hidden');
                            });
                            $judgeList.append($btn);
                        });
                        $judgeOverlay.removeClass('hidden');
                    }
                    break;
                case 'game_over':
                    addLog('系统', msg.message || '游戏结束', 'msg-sys');
                    if (msg.rankings) {
                        const text = msg.rankings.map((r, i) => `${i + 1}. ${r.name} (${r.score})`).join(' | ');
                        addLog('系统', `排名: ${text}`, 'msg-sys');
                    }
                    currentPhase = 'post_game';
                    updateStatusBar();
                    break;
                case 'admin_result':
                    if (msg.success === false) {
                        pushAdminLog(`${msg.command || 'admin'} 失败: ${msg.message || '未知错误'}`, 'error');
                    } else if (msg.command) {
                        pushAdminLog(`${msg.command} 执行成功`, 'success');
                    } else {
                        pushAdminLog('管理员命令执行完成', 'success');
                    }
                    if (msg.command === 'status') {
                        renderAdminStatus(msg.data);
                    } else if (msg.command === 'rooms') {
                        renderAdminRooms(msg.data);
                    } else if (msg.command === 'players') {
                        renderAdminPlayers(msg.data);
                    } else if (msg.command === 'room') {
                        renderAdminRooms(msg.data ? [msg.data] : []);
                        if (msg.data) {
                            $adminTabs.removeClass('active');
                            $adminTabs.filter('[data-tab="rooms"]').addClass('active');
                            $adminPanel.find('.admin-tab').removeClass('active');
                            $adminPanel.find('.admin-tab[data-tab="rooms"]').addClass('active');
                        }
                    }
                    if (['kick', 'mute', 'unmute', 'ban', 'unban', 'force_start', 'force_end', 'clear_canvas', 'set_word', 'set_config'].includes(msg.command)) {
                        setTimeout(refreshAdminPanels, 300);
                    }
                    break;
                case 'system':
                    if (msg.phase) {
                        currentPhase = msg.phase;
                        if (msg.painter_fd) currentPainterFd = msg.painter_fd;
                        if (msg.time_limit) phaseEndAt = Date.now() + msg.time_limit * 1000;
                        if (msg.hint) currentHint = msg.hint;
                        updateStatusBar();
                    }
                    addLog('系统', msg.message, 'msg-sys');
                    break;
                default:
                    if (msg.room_id && msg.room_info) {
                        $roomListPanel.hide();
                        resizeCanvas(false);
                        currentRoomId = msg.room_id;
                        currentRoomInfo = msg.room_info;
                        currentPhase = msg.room_info.phase || currentPhase;
                        currentPainterFd = msg.room_info.current_painter ? msg.room_info.current_painter.fd : null;
                        $roomInfo.text(` | 房间: ${msg.room_id} (${msg.room_info.player_count}人) | ${msg.room_info.phase_name || ''}`);
                        addLog('系统', `加入房间 ${msg.room_id}`, 'msg-sys');
                        $roomListPanel.addClass('room-list-hidden');
                        updateStatusBar();
                    }
                    break;
            }
        };

        const connectWs = (username, pwd, isRegister = false) => {
            const wsUrl = `${window.location.protocol === 'https:' ? 'wss:' : 'ws:'}//${window.location.host}?token=${userToken}`;
            if (ws) {
                ws.close();
                if (pingInterval) clearInterval(pingInterval);
            }
            ws = new WebSocket(wsUrl);
            ws.onopen = () => {
                $connectionStatus.removeClass('disconnected').addClass('connected').text('延迟: 0ms');
                if (isRegister) {
                    ws.send(JSON.stringify({
                        action: 'register',
                        username,
                        password: pwd,
                        nickname: $('#regNickname').val().trim(),
                    }));
                } else if (!userToken && username && pwd) {
                    ws.send(JSON.stringify({ action: 'login', username, password: pwd }));
                } else if (userToken) {
                    $authOverlay.hide();
                }
                startPingInterval();
                setTimeout(sendPing, 100);
            };
            ws.onmessage = handleWsMessage;
            ws.onclose = () => {
                $connectionStatus.removeClass('connected').addClass('disconnected').text('断开');
                addLog('系统', '连接断开', 'msg-err');
                if (pingInterval) clearInterval(pingInterval);
            };
        };

        $('#loginBtn').on('click', () => {
            const nick = $loginUsername.val().trim();
            const pwd = $loginPassword.val().trim();
            clearInputErrors();
            if (!nick) return showFieldError('loginUsername', '请输入昵称');
            if (!pwd) return showFieldError('loginPassword', '请输入密码');
            connectWs(nick, pwd, false);
        });

        $('#showRegisterBtn').on('click', () => {
            $loginCard.addClass('hidden');
            $registerCard.removeClass('hidden');
            clearInputErrors();
        });

        $('#registerBtn').on('click', () => {
            const username = $regUsername.val().trim();
            const nickname = $regNickname.val().trim();
            const pwd = $regPassword.val().trim();
            const confirm = $regConfirm.val().trim();
            clearInputErrors();
            if (!username) return showFieldError('regUsername', '用户名必填');
            if (!nickname) return showFieldError('regNickname', '昵称必填');
            if (!pwd) return showFieldError('regPassword', '密码必填');
            if (pwd !== confirm) return showFieldError('regConfirm', '两次密码不一致');
            connectWs(username, pwd, true);
        });

        $('#backToLogin').on('click', () => {
            $registerCard.addClass('hidden');
            $loginCard.removeClass('hidden');
            clearInputErrors();
        });

        $roomListContainer.on('click', '.room-item', function () {
            const rid = $(this).data('room-id');
            if (!rid) return;
            if (!ws || ws.readyState !== WebSocket.OPEN) {
                addLog('系统', 'WebSocket未连接', 'msg-err');
                return;
            }
            ws.send(JSON.stringify({ action: 'join', room_id: rid }));
            addLog('系统', `尝试加入房间 ${rid}...`, 'msg-sys');
        });

        $htmlCreateBtn.on('click', () => {
            if (!ws || ws.readyState !== WebSocket.OPEN) {
                addLog('系统', 'WebSocket未连接', 'msg-err');
                return;
            }
            ws.send(JSON.stringify({ action: 'create_room' }));
            addLog('系统', '创建房间请求已发送', 'msg-sys');
        });

        $startGameBtn.on('click', () => {
            if (!currentRoomId) return;
            ws?.send(JSON.stringify({ action: 'start_game', room_id: currentRoomId }));
        });

        $leaveRoomBtn.on('click', () => {
            if (!currentRoomId) return;
            ws?.send(JSON.stringify({ action: 'leave' }));
            currentRoomId = null;
            currentRoomInfo = null;
            currentPhase = 'waiting';
            currentPainterFd = null;
            currentWord = '';
            currentHint = '';
            $roomInfo.text(' | 房间: 未加入');
            $roomListPanel.removeClass('room-list-hidden').show();
            updateStatusBar();
        });

        $clearCanvasBtn.on('click', () => {
            if (currentRoomId && ws?.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ action: 'clear_canvas' }));
            }
        });

        $adminToggleBtn.on('click', () => {
            $adminPanel.toggleClass('hidden');
        });

        $('#adminSendBtn').on('click', () => {
            const raw = $('#adminCommandInput').val().trim();
            if (!raw) return;
            sendAdminCommand(raw);
            $('#adminCommandInput').val('');
        });

        $adminPanel.on('click', '.admin-quick button', function () {
            const cmd = $(this).data('cmd');
            if (!cmd) return;
            if (cmd === 'broadcast') {
                $('#adminCommandInput').val('broadcast message=').focus();
                return;
            }
            sendAdminCommand(cmd);
        });

        $('#adminCommandInput').on('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                $('#adminSendBtn').trigger('click');
            }
        });

        $adminTabs.on('click', function () {
            const tab = $(this).data('tab');
            $adminTabs.removeClass('active');
            $(this).addClass('active');
            $adminPanel.find('.admin-tab').removeClass('active');
            $adminPanel.find(`.admin-tab[data-tab="${tab}"]`).addClass('active');
        });

        $adminPanel.on('click', '[data-admin-action]', function () {
            const action = $(this).data('admin-action');
            const roomId = $(this).data('room-id');
            const fd = $(this).data('fd');
            const userId = $(this).data('user-id');

            if (action === 'room' && roomId) {
                sendAdminCommand(`room room_id=${roomId}`);
                return;
            }
            if (action === 'force_start' && roomId) {
                sendAdminCommand(`force_start room_id=${roomId}`);
                return;
            }
            if (action === 'force_end' && roomId) {
                sendAdminCommand(`force_end room_id=${roomId}`);
                return;
            }
            if (action === 'clear_canvas' && roomId) {
                sendAdminCommand(`clear_canvas room_id=${roomId}`);
                return;
            }
            if (action === 'kick' && fd) {
                sendAdminCommand(`kick fd=${fd}`);
                return;
            }
            if (action === 'mute' && fd) {
                sendAdminCommand(`mute fd=${fd}`);
                return;
            }
            if (action === 'unmute' && fd) {
                sendAdminCommand(`unmute fd=${fd}`);
                return;
            }
            if (action === 'ban' && userId) {
                const minutes = window.prompt('封禁分钟数(留空为永久):', '30');
                if (minutes === null) return;
                const minutesPart = minutes ? ` minutes=${minutes}` : '';
                sendAdminCommand(`ban user_id=${userId}${minutesPart}`);
                return;
            }
            pushAdminLog('无法识别的管理员操作', 'error');
        });

        $('#judgeCancel').on('click', () => {
            $judgeOverlay.addClass('hidden');
        });

        $('#profileBtn').on('click', () => {
            if (ws?.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ action: 'profile' }));
            }
        });

        $('#logoutBtn').on('click', () => {
            userToken = '';
            localStorage.removeItem('userToken');
            currentUser = null;
            updatePlayerChip();
            $authOverlay.removeClass('hidden');
            if (ws?.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ action: 'logout' }));
            }
        });

        $('#profileClose').on('click', () => {
            $profileModal.addClass('hidden');
        });

        // 移动端兼容优化的 getPos 函数
        const getPos = (e) => {
            const rect = canvas.getBoundingClientRect();
            const scaleX = canvas.width / rect.width;
            const scaleY = canvas.height / rect.height;

            let clientX, clientY;
            const evt = e.originalEvent || e;

            if (evt.touches && evt.touches.length > 0) {
                clientX = evt.touches[0].clientX;
                clientY = evt.touches[0].clientY;
            } else if (evt.changedTouches && evt.changedTouches.length > 0) {
                clientX = evt.changedTouches[0].clientX;
                clientY = evt.changedTouches[0].clientY;
            } else {
                clientX = evt.clientX;
                clientY = evt.clientY;
            }

            let x = (clientX - rect.left) * scaleX;
            let y = (clientY - rect.top) * scaleY;
            return {
                x: Math.max(0, Math.min(canvas.width, Math.round(x))),
                y: Math.max(0, Math.min(canvas.height, Math.round(y))),
            };
        };

        const startStroke = (e) => {
            if (!canDraw()) return;
            e.preventDefault();
            const p = getPos(e);
            if (currentConfig.tool === 'text') {
                const txt = prompt('文字');
                if (txt) {
                    ctx.fillStyle = currentConfig.color;
                    ctx.font = `bold ${currentConfig.width * 4}px Menlo`;
                    ctx.fillText(txt, p.x, p.y);
                    updateSavedImageData();
                    ws?.send(JSON.stringify({
                        action: 'draw_batch',
                        data: [[3, p.x, p.y, txt, currentConfig.color, currentConfig.width]],
                    }));
                }
                return;
            }
            isDrawing = true;
            lastPoint = p;
            if (['brush', 'eraser'].includes(currentConfig.tool)) {
                const c = currentConfig.tool === 'eraser' ? '#fff' : currentConfig.color;
                ctx.fillStyle = c;
                ctx.beginPath();
                ctx.arc(p.x, p.y, currentConfig.width / 2, 0, 2 * Math.PI);
                ctx.fill();
                drawQueue.push([1, p.x, p.y, c, currentConfig.width, currentConfig.tool]);
            }
        };

        const moveStroke = (e) => {
            if (!isDrawing || !canDraw()) return;
            e.preventDefault();
            const p = getPos(e);
            if (['brush', 'eraser'].includes(currentConfig.tool)) {
                const dist = Math.hypot(p.x - lastPoint.x, p.y - lastPoint.y);
                if (dist >= MIN_DISTANCE) {
                    const c = currentConfig.tool === 'eraser' ? '#fff' : currentConfig.color;
                    ctx.strokeStyle = c;
                    ctx.lineWidth = currentConfig.width;
                    ctx.beginPath();
                    ctx.moveTo(lastPoint.x, lastPoint.y);
                    ctx.lineTo(p.x, p.y);
                    ctx.stroke();
                    drawQueue.push([2, p.x, p.y]);
                    lastPoint = p;
                }
            }
        };

        const endStroke = (e) => {
            if (!isDrawing || !canDraw()) return;
            const p = getPos(e);
            if (['line', 'rect', 'ellipse'].includes(currentConfig.tool) && lastPoint) {
                const x1 = lastPoint.x, y1 = lastPoint.y, x2 = p.x, y2 = p.y;
                ctx.strokeStyle = currentConfig.color;
                ctx.lineWidth = currentConfig.width;
                if (currentConfig.tool === 'line') {
                    ctx.beginPath();
                    ctx.moveTo(x1, y1);
                    ctx.lineTo(x2, y2);
                    ctx.stroke();
                } else if (currentConfig.tool === 'rect') {
                    ctx.strokeRect(Math.min(x1, x2), Math.min(y1, y2), Math.abs(x2 - x1), Math.abs(y2 - y1));
                } else if (currentConfig.tool === 'ellipse') {
                    ctx.beginPath();
                    ctx.ellipse((x1 + x2) / 2, (y1 + y2) / 2, Math.abs(x2 - x1) / 2, Math.abs(y2 - y1) / 2, 0, 0, 2 * Math.PI);
                    ctx.stroke();
                }
                drawQueue.push([4, x1, y1, x2, y2, currentConfig.tool, currentConfig.color, currentConfig.width]);
                updateSavedImageData();
            } else {
                updateSavedImageData();
            }
            isDrawing = false;
            drawQueue.push([0, 0, 0]);
        };

        $canvas.on('mousedown touchstart', startStroke)
            .on('mousemove touchmove', moveStroke)
            .on('mouseup touchend mouseout', endStroke);

        $('.tool-btn[data-tool]').on('click', function () {
            setTool($(this).data('tool'));
        });

        $('.color-btn').on('click', function () {
            setColor($(this).data('color'), $(this));
        });

        $nativePicker.on('input', (e) => {
            currentConfig.color = e.target.value;
            setTool('brush');
            $('.color-btn').removeClass('active');
        });

        $lineWidth.on('input', (e) => {
            currentConfig.width = +e.target.value;
        });

        $('#importBtn').on('click', () => {
            if (!canDraw()) return;
            $importInput.trigger('click');
        });

        $importInput.on('change', async (e) => {
            const file = e.target.files?.[0];
            if (!file) return;
            if (!userToken) {
                addLog('系统', '请先登录后再上传', 'msg-err');
                return;
            }
            const form = new FormData();
            form.append('file', file);
            try {
                const res = await fetch('/api/upload', {
                    method: 'POST',
                    headers: { token: userToken },
                    body: form
                });
                const data = await res.json();
                if (data.file_path) {
                    ws?.send(JSON.stringify({ action: 'import_image', file_path: data.file_path }));
                } else {
                    addLog('系统', data.error || '上传失败', 'msg-err');
                }
            } catch (err) {
                addLog('系统', '上传失败', 'msg-err');
            }
        });

        $('#exportBtn').on('click', () => {
            const a = $('<a>').attr({ download: 'draw.png', href: canvas.toDataURL() })[0];
            a.click();
        });

        $('#zoomOut').on('click', () => {
            zoom *= 0.9;
            zoom = Math.min(3, Math.max(0.3, zoom));
            $canvas.css('transform', `scale(${zoom})`);
            $('#zoomLevel').text(Math.round(zoom * 100) + '%');
        });

        $('#zoomIn').on('click', () => {
            zoom *= 1.1;
            zoom = Math.min(3, Math.max(0.3, zoom));
            $canvas.css('transform', `scale(${zoom})`);
            $('#zoomLevel').text(Math.round(zoom * 100) + '%');
        });

        $('#fullscreenBtn').on('click', () => {
            const elem = $('.canvas-area')[0];
            if (!document.fullscreenElement) elem.requestFullscreen();
            else document.exitFullscreen();
        });

        $('#sendChatBtn').on('click', () => {
            const v = $('#chatInput').val().trim();
            if (v && ws?.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ action: 'chat', message: v }));
                $('#chatInput').val('');
            }
        });

        $('#chatInput').on('keypress', (e) => {
            if (e.which === 13) $('#sendChatBtn').click();
        });

        $('#foldToggle').on('click', function () {
            const $p = $('#foldPanel');
            if ($p.is(':visible')) {
                $p.hide();
                $(this).text('◀');
            } else {
                $p.show();
                $(this).text('▶');
            }
        });

        // 移动端兼容优化的窗口重置大小逻辑，防软键盘干扰
        let resizeTimer;
        let lastWinWidth = $(window).width();
        $(window).on('resize', () => {
            const currentWidth = $(window).width();
            const isMobile = ('ontouchstart' in window) || (navigator.maxTouchPoints > 0);

            if (!isMobile || Math.abs(currentWidth - lastWinWidth) > 10) {
                clearTimeout(resizeTimer);
                resizeTimer = setTimeout(() => {
                    resizeCanvas(true);
                    lastWinWidth = currentWidth;
                }, 150);
            }
        });

        setInterval(() => {
            if (canDraw() && drawQueue.length && ws?.readyState === WebSocket.OPEN) {
                drawQueue.unshift([5, canvas.width, canvas.height]);
                ws.send(JSON.stringify({ action: 'draw_batch', data: drawQueue }));
                drawQueue = [];
            } else if (!canDraw()) {
                drawQueue = [];
            }
        }, SEND_INTERVAL);

        connectWs('', '', false);
        resizeCanvas(false);

        $('#loginUsername, #loginPassword').on('keypress', (e) => {
            if (e.which === 13) $('#loginBtn').click();
        });
        $('#regUsername, #regNickname, #regPassword, #regConfirmPassword').on('keypress', (e) => {
            if (e.which === 13) $('#registerBtn').click();
        });
    });
})();