/**
 * Script de validation et champs conditionnels pour le formulaire "Devenir membre" (CSLMDB).
 */
document.addEventListener('DOMContentLoaded', function () {
    const formulaire = document.getElementById('formulaire-membre');
    if (!formulaire) {
        return;
    }

    const radiosProfil = Array.from(formulaire.querySelectorAll('input[name="profile_type"]'));
    const blocEleve = document.getElementById('bloc-profil-eleve');
    const blocProfession = document.getElementById('bloc-profil-profession');
    const labelProfession = document.getElementById('label-profession');
    const aideProfession = document.getElementById('aide-profession');

    const prenom = document.getElementById('prenom');
    const nom = document.getElementById('nom');
    const email = document.getElementById('email');
    const telephone = document.getElementById('telephone');
    const classe = document.getElementById('classe');
    const serie = document.getElementById('serie');
    const profession = document.getElementById('profession');
    const motDePasse = document.getElementById('mot_de_passe');
    const confirmationMdp = document.getElementById('confirmation_mot_de_passe');

    function getProfilSelectionne() {
        const checked = radiosProfil.find(function (r) { return r.checked; });
        return checked ? checked.value : 'eleve';
    }

    function basculerChampsProfil(profil) {
        const estEleve = profil === 'eleve';
        const estProf = profil === 'professeur';

        if (blocEleve) {
            blocEleve.classList.toggle('d-none', !estEleve);
        }
        if (classe) {
            classe.disabled = !estEleve;
            classe.required = estEleve;
            if (!estEleve) {
                classe.classList.remove('is-invalid');
            }
        }
        if (serie) {
            serie.disabled = !estEleve;
            serie.required = estEleve;
            if (!estEleve) {
                serie.classList.remove('is-invalid');
            }
        }

        if (blocProfession) {
            blocProfession.classList.toggle('d-none', estEleve);
        }
        if (profession) {
            profession.disabled = estEleve;
            profession.required = !estEleve;
            if (estEleve) {
                profession.classList.remove('is-invalid');
            } else if (estProf) {
                profession.placeholder = 'Ex: Professeur de Mathématiques, Physique-Chimie, SVT...';
            } else {
                profession.placeholder = "Ex: Technicien de laboratoire, Étudiant, Parent d'élève, Partenaire...";
            }
        }
        if (labelProfession) {
            labelProfession.textContent = estProf ? 'Profession *' : 'Fonction ou profession *';
        }
        if (aideProfession) {
            aideProfession.textContent = estProf
                ? 'Cette profession apparaîtra sur votre carte officielle avec la mention PROFESSEUR.'
                : 'Cette fonction ou profession apparaîtra directement sur votre carte officielle.';
        }
    }

    function majOptionsSerie(preserveSelection) {
        if (!classe || !serie) return;
        const currentVal = serie.value;
        Array.from(serie.options).forEach(function (option) {
            option.disabled = option.value !== '';
        });

        const val = classe.value;
        if (val === 'Seconde') {
            activerOption('S');
            activerOption('Autre');
        } else if (val === 'Première' || val === 'Premiere' || val === 'Terminale' || val === 'Terminal') {
            activerOption('S1');
            activerOption('S2');
            activerOption('Autre');
        } else if (val === 'Supérieur' || val === 'Superieur') {
            activerOption('Autre');
            if (!preserveSelection) {
                serie.value = 'Autre';
            }
        } else {
            Array.from(serie.options).forEach(function (option) {
                option.disabled = false;
            });
        }

        if (preserveSelection && currentVal) {
            const opt = serie.querySelector('option[value="' + currentVal + '"]');
            if (opt && !opt.disabled) {
                serie.value = currentVal;
                return;
            }
        }
        if (!preserveSelection && val !== 'Supérieur' && val !== 'Superieur') {
            serie.value = '';
        }
    }

    function activerOption(valeur) {
        if (!serie) return;
        const opt = serie.querySelector('option[value="' + valeur + '"]');
        if (opt) {
            opt.disabled = false;
        }
    }

    // Initialisation au chargement
    basculerChampsProfil(getProfilSelectionne());
    if (classe && classe.value) {
        majOptionsSerie(true);
    }

    radiosProfil.forEach(function (radio) {
        radio.addEventListener('change', function () {
            basculerChampsProfil(getProfilSelectionne());
        });
    });

    if (classe) {
        classe.addEventListener('change', function () {
            majOptionsSerie(false);
        });
    }

    formulaire.addEventListener('submit', function (e) {
        let formulaireValide = true;
        let premierChampInvalide = null;

        formulaire.querySelectorAll('.invalid-feedback').forEach(function (el) {
            el.textContent = '';
        });
        formulaire.querySelectorAll('input, select').forEach(function (champ) {
            champ.classList.remove('is-invalid');
        });

        function marquerErreur(champ, message) {
            afficherErreur(champ, message);
            formulaireValide = false;
            if (!premierChampInvalide) {
                premierChampInvalide = champ;
            }
        }

        const profil = getProfilSelectionne();
        const regexNom = /^[a-zA-ZÀ-ÿ\-'\s]+$/;

        if (prenom.value.trim() === '') {
            marquerErreur(prenom, 'Le prénom est obligatoire.');
        } else if (!regexNom.test(prenom.value.trim())) {
            marquerErreur(prenom, 'Le prénom ne doit contenir que des lettres, espaces, tirets ou apostrophes.');
        }

        if (nom.value.trim() === '') {
            marquerErreur(nom, 'Le nom est obligatoire.');
        } else if (!regexNom.test(nom.value.trim())) {
            marquerErreur(nom, 'Le nom ne doit contenir que des lettres, espaces, tirets ou apostrophes.');
        }

        if (email.value.trim() !== '' && !estEmailValide(email.value.trim())) {
            marquerErreur(email, "Format d'adresse e-mail invalide.");
        }

        if (telephone.value.trim() === '') {
            marquerErreur(telephone, 'Le numéro de téléphone est obligatoire.');
        } else if (!estTelephoneValide(telephone.value.trim())) {
            marquerErreur(telephone, 'Format de téléphone invalide (ex: 77 123 45 67).');
        }

        if (profil === 'eleve') {
            if (classe.value === '') {
                marquerErreur(classe, 'Veuillez sélectionner une classe.');
            }
            if (serie.value === '') {
                marquerErreur(serie, 'Veuillez sélectionner une série.');
            } else if (classe.value === 'Seconde' && serie.value !== 'S' && serie.value !== 'Autre') {
                marquerErreur(serie, 'Pour la classe de Seconde, sélectionnez S ou Autre.');
            }
        } else if (profession) {
            const profVal = profession.value.trim();
            if (profVal === '') {
                marquerErreur(
                    profession,
                    profil === 'professeur'
                        ? 'Veuillez renseigner votre profession ou discipline.'
                        : 'Veuillez renseigner votre fonction ou profession.'
                );
            } else if (profVal.length < 2 || profVal.length > 120) {
                marquerErreur(profession, 'Ce champ doit contenir entre 2 et 120 caractères.');
            }
        }

        if (motDePasse) {
            if (motDePasse.value === '') {
                marquerErreur(motDePasse, 'Le mot de passe est obligatoire.');
            } else if (motDePasse.value.length < 8) {
                marquerErreur(motDePasse, 'Le mot de passe doit contenir au moins 8 caractères.');
            }
        }

        if (confirmationMdp && motDePasse && confirmationMdp.value !== motDePasse.value) {
            marquerErreur(confirmationMdp, 'Les mots de passe ne correspondent pas.');
        }

        if (!formulaireValide) {
            e.preventDefault();
            if (premierChampInvalide) {
                premierChampInvalide.focus();
            }
        }
    });

    function afficherErreur(champ, message) {
        champ.classList.add('is-invalid');
        const bloc = champ.closest('.mb-4, .mb-3, .col-md-6') || champ.parentElement;
        const conteneurErreur = bloc ? bloc.querySelector('.invalid-feedback') : null;
        if (conteneurErreur) {
            conteneurErreur.textContent = message;
            conteneurErreur.classList.add('d-block');
        }
    }

    function estEmailValide(val) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val);
    }

    function estTelephoneValide(val) {
        const clean = val.replace(/[\s.\-()]+/g, '').replace(/^(?:\+|00)?221/, '');
        return /^(77|78|76|70|75)[0-9]{7}$/.test(clean);
    }
});
