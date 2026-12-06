/*
 * This file is part of wsc_swplugin_aiseotools.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

import template from './sw-cms-el-wsc-subcategory-columns.html.twig';
import './sw-cms-el-wsc-subcategory-columns.scss';

export default {
    template,

    mixins: [
        Shopware.Mixin.getByName('cms-element'),
    ],

    computed: {
        categories() {
            return this.element.data && this.element.data.categories ? this.element.data.categories : [];
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.initElementConfig('wsc-subcategory-columns');
            this.initElementData('wsc-subcategory-columns');
        },

        categoryName(category) {
            return category.translated && category.translated.name ? category.translated.name : category.name;
        },
    },
};
