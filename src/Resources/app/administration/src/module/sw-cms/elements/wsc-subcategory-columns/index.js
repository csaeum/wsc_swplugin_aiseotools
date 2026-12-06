/*
 * This file is part of wsc_swplugin_aiseotools.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

Shopware.Component.register('sw-cms-el-preview-wsc-subcategory-columns', () => import('./preview'));
Shopware.Component.register('sw-cms-el-config-wsc-subcategory-columns', () => import('./config'));
Shopware.Component.register('sw-cms-el-wsc-subcategory-columns', () => import('./component'));

Shopware.Service('cmsService').registerCmsElement({
    name: 'wsc-subcategory-columns',
    label: 'wsc-cms.elements.subcategoryColumns.label',
    component: 'sw-cms-el-wsc-subcategory-columns',
    configComponent: 'sw-cms-el-config-wsc-subcategory-columns',
    previewComponent: 'sw-cms-el-preview-wsc-subcategory-columns',
    defaultConfig: {
        category: {
            source: 'static',
            value: null,
        },
        columnClasses: {
            source: 'static',
            value: 'col-6 col-md-4',
        },
    },
});
