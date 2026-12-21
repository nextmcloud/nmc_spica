/*
 * @copyright Copyright (c) 2021 Julius Härtl <jus@bitgrid.net>
 *
 * @author Julius Härtl <jus@bitgrid.net>
 *
 * @license GNU AGPL version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 *
 */

(function () {
    'use strict';

    function renderHeader() {
        const headerEnd = document.querySelector('.header-end');

        if (!headerEnd || document.getElementById('nmc_spica')) {
            return;
        }

        const mailUrl = OCP.InitialState.loadState('nmc_spica', 'mail-url', '');

        if (typeof mailUrl !== 'string' || mailUrl.trim() === '') {
            return;
        }

        let url;

        try {
            url = new URL(mailUrl, document.baseURI);
        } catch {
            return;
        }

        if (url.protocol !== 'https:' && url.protocol !== 'http:') {
            return;
        }

        const rawCount = Number(
            OCP.InitialState.loadState('nmc_spica', 'unread-counter', 0),
        );

        const count = Number.isFinite(rawCount)
            ? Math.max(0, Math.trunc(rawCount))
            : 0;

        const hasUnread = count > 0;

        const icon = document.createElement('div');
        icon.className = 'icon-mail';
        icon.setAttribute('aria-hidden', 'true');

        const badge = document.createElement('span');
        badge.className = 'unread-badge' + (hasUnread ? ' has-unread' : '');
        badge.textContent = String(count);
        badge.setAttribute('aria-hidden', 'true');

        const label = document.createElement('div');
        label.textContent = t('core', 'Email');
        label.setAttribute('aria-hidden', 'true');

        const parentMailWrapper = document.createElement('div');
        parentMailWrapper.id = 'nmc_spica';

        const mailWrapper = document.createElement('a');
        mailWrapper.href = url.href;
        mailWrapper.target = '_blank';
        mailWrapper.rel = 'noopener';
        mailWrapper.className = 'nmc_spica_wrapper';

        let ariaLabel = t('core', 'Email');

        if (hasUnread) {
            ariaLabel += ', ' + count + ' unread';
        }

        ariaLabel += ', opens in new tab';
        mailWrapper.setAttribute('aria-label', ariaLabel);

        mailWrapper.appendChild(icon);
        mailWrapper.appendChild(badge);
        mailWrapper.appendChild(label);

        parentMailWrapper.appendChild(mailWrapper);

        const userMenu = document.getElementById('user-menu');

        headerEnd.insertBefore(
            parentMailWrapper,
            userMenu?.parentElement === headerEnd ? userMenu : null,
        );
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', renderHeader, { once: true });
    } else {
        renderHeader();
    }
})();
