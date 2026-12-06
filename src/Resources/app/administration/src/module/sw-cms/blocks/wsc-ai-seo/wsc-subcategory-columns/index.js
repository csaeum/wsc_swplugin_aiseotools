/*
 * This file is part of wsc_swplugin_aiseotools.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

Shopware.Component.register('sw-cms-preview-wsc-subcategory-columns', () => import('./preview'));
Shopware.Component.register('sw-cms-block-wsc-subcategory-columns', () => import('./component'));

Shopware.Service('cmsService').registerCmsBlock({
    name: 'wsc-subcategory-columns',
    label: 'wsc-cms.blocks.subcategoryColumns.label',
    category: 'wsc-ai-seo',
    component: 'sw-cms-block-wsc-subcategory-columns',
    previewComponent: 'sw-cms-preview-wsc-subcategory-columns',
    defaultConfig: {
        marginBottom: '20px',
        marginTop: '20px',
        marginLeft: null,
        marginRight: null,
        sizingMode: 'boxed',
    },
    slots: {
        content: 'wsc-subcategory-columns',
    },
});
