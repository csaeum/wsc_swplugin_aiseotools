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
