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
