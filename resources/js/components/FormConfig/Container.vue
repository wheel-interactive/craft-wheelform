<template>
<div id="content" class="content-pane">
    <div id="sidebar" class="sidebar" style="display:block;">
        <nav>
            <ul>
                <li>
                    <a @click.prevent="handleViewChange('form')" :class="activeTabClasses('form')">
                        <span class="label">{{ 'Form Settings' | t('wheelform')}}</span>
                    </a>
                </li>
                <li>
                    <a @click.prevent="handleViewChange('field')" :class="activeTabClasses('field')">
                        <span class="label">{{ 'Field Settings' | t('wheelform')}}</span>
                    </a>
                </li>
            </ul>
        </nav>
    </div>
    <div id="wheelform-content">
        <i class="fas fa-spinner fa-spin" v-show="currentView == 'loading'"></i>

        <Settings
            v-show="currentView == 'form'"
            :form="form"
            @handle-form-setting="handleSettingsInput"
            @handle-form-option-change="handleFormOptionChange"
        />

        <div v-show="currentView == 'field'" class="wheelform-container">
            <div class="row">
                <div class="col-sm">
                    <h3>{{ 'Form Fields' |t('wheelform')}}</h3>
                    <div class="row">
                        <div class="col">
                            <a @click.prevent="handleCollapseExpandFields" class="btn primary pull-right" style="margin-bottom:10px;">{{ areExpanded ? "Collapse" : "Expand" | t('wheelform') }}</a>
                        </div>
                    </div>
                    <draggable
                        :list="form.fields"
                        :handle="'.wheelform-field-handle'"
                        :group="'field-types'"
                        @end="onDragEnd"
                        @add="onDragAdd"
                        class="field-container mb-20">

                        <component
                            v-for="(field, index) in form.fields"
                            :key="field.key"
                            :index="index"
                            :name="field.name"
                            :required="field.required"
                            :index_view="field.index_view"
                            :options="field.options"
                            :configuration="field.config"
                            :type="field.type"
                            :errors="field.errors"
                            :isActive="field.isActive"
                            @delete-field="deleteField(index)"
                            @update-field-property="updateFieldProperty"
                            @update-field-option="handleFieldOptionChange"
                            :is="field.fieldComponent">
                        </component>

                    </draggable>
                </div>
                <div class="col-sm-4">
                    <h3>{{ 'Field Types' |t('wheelform')}}</h3>
                    <draggable
                        :list="fieldTypes"
                        :group="{ name: 'field-types', pull: 'clone', put: false }"
                        :sort="false"
                        :clone="clone"
                        class="field-container"
                    >
                    <div class="field-type"
                        v-for="(fieldType, index) in fieldTypes"
                        :key="index"
                    >
                        {{ fieldType.name }}
                    </div>
                    </draggable>
                </div>
            </div>
        </div>
        <div class="field action-buttons wheelform-container">
            <div class="row">
                <div class="col">
                    <button @click.prevent="handleSaveSettings" :disabled="isSaving || isLoading" class="btn submit">{{'Save'|t('wheelform')}}</button>
                    <a :href="getBackUrl" class="btn primary">{{'Back'|t('wheelform')}}</a>
                </div>
                <div class="col">
                    <a @click.prevent="handleDelete" class="form-field-rm pull-right">{{ 'Delete' |t('wheelform')}}</a>
                </div>
            </div>
        </div>
    </div>
</div>
</template>

<script>
import axios from 'axios';
import draggable from 'vuedraggable';
import toastr from 'toastr';
import Settings from './Settings.vue';

export default {
    components:{
        draggable,
        Settings,
    },
    data() {
        return {
            nextFieldKey: 1,
            isLoading: true,
            isSaving: false,
            fieldTypes: [],
            currentView: 'loading',
            cpUrl: '',
            cpUrlQuery: '',
            form: {
                id: null,
                name: "",
                to_email: "",
                active: 1,
                save_entry: 1,
                recaptcha: 0,
                send_email: 1,
                fields: [],
                options: this.getDefaultFormOptions(),
            },
        }
    },
    mounted()
    {
        const craftCpUrlParts = window.Craft.baseCpUrl.split('?');
        this.cpUrl = craftCpUrlParts[0];
        if (craftCpUrlParts.length > 1) {
            this.cpUrlQuery = craftCpUrlParts[1];
        }
        const form_id = window.Wheelform.form_id;
        this.fieldTypes = window.Wheelform.fieldTypes;

        if (! form_id) {
            this.isLoading = false;
            this.currentView = 'form';
        } else {
            axios.get(this.cpUrl + '?action=wheelform/form/get-settings&form_id='+form_id+'&'+this.getCpUrlQuery(false))
            .then((res) => {
                if(res.data) {
                    const form = res.data;
                    if(form) {
                        form.options = Object.assign(this.getDefaultFormOptions(), form.options);
                        //parse fields
                        form.fields = form.fields ? form.fields : [];
                        for (let index = 0; index < form.fields.length; index++) {
                            // only get options that belong to that fieldType
                            const fieldType = this.fieldTypes.find((fieldType) => {
                                return (form.fields[index].type == fieldType.type);
                            });

                            if(! fieldType) {
                                continue;
                            }

                            let fieldOptions = this.getOptionsFromConfig(fieldType.config);
                            const options = form.fields[index].options ? form.fields[index].options : {};

                            //set Options from database
                            Object.keys(options).forEach((key) => {
                                if(fieldOptions.hasOwnProperty(key)) {
                                    fieldOptions[key] = options[key];
                                }
                            });

                            form.fields[index].key = this.nextFieldKey++;
                            form.fields[index].isActive = 0;
                            form.fields[index].errors = {};
                            form.fields[index].config = fieldType.config;
                            form.fields[index].options = fieldOptions;
                        }
                        this.form = form;
                    }
                }
                this.isLoading = false;
                if (this.currentView == 'loading') {
                    this.currentView = 'form';
                }
            }).catch(this.handleRequestError);
        }
    },
    computed: {
        getBackUrl() {
            return this.cpUrl + "/wheelform" + this.getCpUrlQuery();
        },
        areExpanded()
        {
            const activeField = this.form.fields.find((field) => {
                return (field.isActive);
            });

            return (activeField ? true : false);
        }
    },
    methods: {
        clone(fieldType) {
            let field = this.deepClone(fieldType);
            field.key = this.nextFieldKey++;
            field.isActive = 0;
            field.errors = {};
            field.options = this.getOptionsFromConfig(fieldType.config);
            field.name = this.getCorrectName(field);
            return field;
        },
        deepClone(src, exclude = []) {
            let target = {};
            for(let prop in src) {
                if(exclude.indexOf(prop) > -1) {
                    continue;
                }
                // if the value is a nested object, recursively copy all it's properties
                if (Array.isArray(src[prop])) {
                    target[prop] = src[prop]; // for some reason next if statement validates some arrays as objects
                } else if (this.isObject(src[prop])) {
                    target[prop] = this.deepClone(src[prop]);
                } else {
                    target[prop] = src[prop];
                }
            }
            return target;
        },
        isObject(obj) {
            var type = typeof obj;
            return type === 'function' || type === 'object' && !!obj;
        },
        onDragEnd()
        {
            return this.getSortList();
        },
        onDragAdd()
        {
            return this.getSortList();
        },
        getFieldNameError(field)
        {
            const name = field.name.toString().trim();

            if (! name) {
                return Craft.t('wheelform', 'Name cannot be blank.');
            }

            if (! /^[A-Za-z0-9_-]+$/.test(name)) {
                return Craft.t('wheelform', 'Name can only have letters, numbers, dashes and underscores.');
            }

            // Only the later one is wrong, same as when saving
            const first = this.form.fields.find((f) => f.name.toString().trim() === name);
            if (first !== field) {
                return Craft.t('wheelform', 'Name is not unique');
            }

            return null;
        },
        validateFieldNames()
        {
            this.form.fields.forEach((field) => {
                this.$set(field, 'errors', Object.assign({}, field.errors, {name: this.getFieldNameError(field)}));
            });
        },
        updateFieldProperty(index, property, value)
        {
            this.form.fields[index][property] = value;
            if(property == 'name') {
                this.validateFieldNames();
            }
        },
        deleteField(index)
        {
            this.form.fields.splice(index, 1);
            this.validateFieldNames();
        },
        activeTabClasses(view) {
            return {
                sel: (view == this.currentView),
            }
        },
        getCorrectName(field) {
            const names = this.form.fields.map((f) => f.name.toString());
            let name = field.name;
            for (let i = 2; names.includes(name); i++) {
                name = field.name + '_' + i;
            }

            return name;
        },
        getOptionsFromConfig(config = []) {
            let options = {};
            for(let i = 0; i < config.length; i++) {
                if(Array.isArray(config[i].value)) {
                    options[config[i].name] = config[i].value.slice(0);
                } else {
                    options[config[i].name] =  config[i].value;
                }
            }

            return options;
        },
        getSortList()
        {
            this.form.fields.forEach((item, index) => {
                item.order = index + 1;
            });
        },

        //Getters
        getDefaultFormOptions()
        {
            return {
                honeypot: "",
                honeypot_value: "",
                email_subject: "",
                user_notification: 0,
            };
        },
        getCpUrlQuery(separator = true)
        {
            let toReturn = (separator ? '?' : '');
            toReturn = toReturn + (this.cpUrlQuery ? this.cpUrlQuery : '' );
            return toReturn;
        },

        // Handles
        handleSettingsInput(key, value) {
            this.form[key] = value;
        },
        handleFormOptionChange(option, value)
        {
            this.form.options[option] = value;
        },
        handleFieldOptionChange(index, option, value)
        {
            this.form.fields[index].options[option] = value;
        },
        handleSaveSettings()
        {
            let headers = {
                'Content-Type': 'application/json',
                'X-CSRF-Token': Craft.csrfTokenValue,
            };

            this.getSortList();
            this.isSaving = true;
            // The list can change before the response arrives
            const fields = this.form.fields.slice();

            axios.post(this.cpUrl + "/wheelform/form/save" + this.getCpUrlQuery(), this.form, {headers: headers})
                .then((res) => {
                    const success = res.data.success;
                    if(success) {
                        this.form.id = res.data.form_id;
                        // New fields need their ID, saving again would create them twice
                        fields.forEach((field, index) => {
                            this.$set(field, 'id', res.data.fields[index].id);
                            this.$set(field, 'errors', {});
                        });
                        toastr.success('Success', res.data.message);
                    } else {
                        this.showFieldErrors(fields, res.data.fieldErrors || {});
                        let msg = "";
                        const errors = res.data.errors;
                        for(let prop in errors) {
                            msg += errors[prop] + "<br/>";
                        }
                        toastr.error("Error", msg);
                    }
                })
                .catch(this.handleRequestError)
                .then(() => {
                    this.isSaving = false;
                });
        },
        showFieldErrors(fields, fieldErrors)
        {
            fields.forEach((field, index) => {
                const errors = {};
                Object.keys(fieldErrors[index] || {}).forEach((property) => {
                    errors[property] = fieldErrors[index][property].join(' ');
                });
                this.$set(field, 'errors', errors);
                if (Object.keys(errors).length > 0) {
                    field.isActive = true;
                    this.currentView = 'field';
                }
            });
        },
        handleRequestError(error)
        {
            console.error(error);
            const data = error.response ? error.response.data : null;
            const message = (data && data.message) ? data.message : Craft.t('wheelform', 'Something went wrong, nothing was saved. Please try again.');
            toastr.error("Error", message);
        },
        handleDelete()
        {
            const result = window.confirm(Craft.t('wheelform', "Are you sure you want to delete Form")+ ": " + this.form.name);
            if(result)
            {
                let headers = {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': Craft.csrfTokenValue,
                };

                axios.post(this.cpUrl + "/wheelform/form/delete" + this.getCpUrlQuery(), this.form, {headers: headers})
                    .then((res) => {
                        const success = res.data.success;
                        if(success) {
                            window.location.replace( this.getBackUrl );
                        } else {
                            let msg = "";
                            const errors = res.data.errors;
                            for(let prop in errors) {
                                msg += errors[prop] + "<br/>";
                            }
                            toastr.error("Error", msg);
                        }
                    }).catch(this.handleRequestError);
            }
        },
        handleViewChange(view) {
            this.currentView = view;
        },
        handleCollapseExpandFields()
        {
            const isActive = ! this.areExpanded;

            this.form.fields.map((field) => {
                field.isActive = isActive;
            });
        }
    }
}
</script>
