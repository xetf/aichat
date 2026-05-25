/**
 * 个人中心页
 */
(function () {
    'use strict';

    var _page = null;

    function init() {
        _page = document.getElementById('page-profile');
        window.addEventListener('m-page-show', function (e) {
            if (e.detail.pageId === 'page-profile') _load();
        });
    }

    function _load() {
        var user = MAuth.getUser();
        if (!user) return;

        _page.innerHTML =
            '<div class="m-push-header">' +
                '<button class="m-push-header__back" id="prof-back">' +
                    '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>' +
                '</button>' +
                '<span class="m-push-header__title">个人中心</span>' +
                '<div class="m-push-header__actions">' +
                    '<button class="m-push-header__home" id="prof-home" title="返回主页">' +
                        '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>' +
                    '</button>' +
                '</div>' +
            '</div>' +
            '<div class="m-profile">' +
                '<div class="m-profile__group">' +
                    '<div class="m-profile__label">用户名</div>' +
                    '<div class="m-profile__value">' + _esc(user.username || '') + '</div>' +
                '</div>' +
                '<div class="m-profile__group">' +
                    '<div class="m-profile__label">昵称</div>' +
                    '<div class="m-profile__row">' +
                        '<input class="m-profile__input" id="prof-nickname" type="text" value="' + _escAttr(user.display_name || '') + '" placeholder="设置昵称" />' +
                        '<button class="m-profile__inline-btn" id="prof-save-nick">保存</button>' +
                    '</div>' +
                '</div>' +
                '<div class="m-profile__group">' +
                    '<div class="m-profile__label">修改密码</div>' +
                    '<input class="m-profile__input" id="prof-old-pwd" type="password" placeholder="当前密码" />' +
                    '<input class="m-profile__input" id="prof-new-pwd" type="password" placeholder="新密码（至少8位）" />' +
                    '<input class="m-profile__input" id="prof-confirm-pwd" type="password" placeholder="确认新密码" />' +
                    '<button class="m-profile__save-btn" id="prof-save-pwd">修改密码</button>' +
                '</div>' +
            '</div>';

        document.getElementById('prof-back').addEventListener('click', function () { MRouter.pop(); });
        document.getElementById('prof-home').addEventListener('click', function () { MRouter.popToRoot(); });
        document.getElementById('prof-save-nick').addEventListener('click', _saveNickname);
        document.getElementById('prof-save-pwd').addEventListener('click', _savePassword);
    }

    function _saveNickname() {
        var btn = document.getElementById('prof-save-nick');
        var nickname = document.getElementById('prof-nickname').value.trim();

        if (!nickname) { MToast.show('昵称不能为空', 'error'); return; }
        if (nickname.length > 30) { MToast.show('昵称不能超过30个字符', 'error'); return; }

        btn.disabled = true;
        btn.textContent = '保存中...';

        MApi.updateProfile({ action: 'update_nickname', display_name: nickname }).then(function () {
            MToast.show('昵称已更新');
            btn.disabled = false;
            btn.textContent = '保存';
            var user = MAuth.getUser();
            if (user) { user.display_name = nickname; MAuth.setUser(user); }
        }).catch(function (err) {
            MToast.show(err.message || '保存失败', 'error');
            btn.disabled = false;
            btn.textContent = '保存';
        });
    }

    function _savePassword() {
        var btn = document.getElementById('prof-save-pwd');
        var oldPwd = document.getElementById('prof-old-pwd').value;
        var newPwd = document.getElementById('prof-new-pwd').value;
        var confirmPwd = document.getElementById('prof-confirm-pwd').value;

        if (!oldPwd) { MToast.show('请输入当前密码', 'error'); return; }
        if (!newPwd) { MToast.show('请输入新密码', 'error'); return; }
        if (newPwd.length < 8) { MToast.show('新密码至少8位', 'error'); return; }
        if (newPwd !== confirmPwd) { MToast.show('两次密码不一致', 'error'); return; }

        btn.disabled = true;
        btn.textContent = '修改中...';

        MApi.updateProfile({
            action: 'change_password',
            old_password: oldPwd,
            new_password: newPwd,
            confirm_password: confirmPwd
        }).then(function () {
            MToast.show('密码已修改');
            btn.disabled = false;
            btn.textContent = '修改密码';
            document.getElementById('prof-old-pwd').value = '';
            document.getElementById('prof-new-pwd').value = '';
            document.getElementById('prof-confirm-pwd').value = '';
        }).catch(function (err) {
            MToast.show(err.message || '修改失败', 'error');
            btn.disabled = false;
            btn.textContent = '修改密码';
        });
    }

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function _escAttr(str) {
        return (str || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    window.MProfile = { init: init };
})();
